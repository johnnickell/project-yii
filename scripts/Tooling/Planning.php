<?php

declare(strict_types=1);

namespace YiiTooling;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Class Planning
 */
final readonly class Planning
{
    public const array LEVELS = ['epics' => 'EPIC', 'tickets' => 'TICKET', 'tasks' => 'TASK'];
    public const array TERMINAL = ['done', 'wontfix'];

    private const array GROUPS = [
        'active'     => 'Active Work',
        'ready'      => 'Ready Frontier',
        'waiting'    => 'Waiting',
        'needs-info' => 'Needs Info',
        'human'      => 'Human Action',
        'triage'     => 'Needs Triage'
    ];
    private const array STATUS_GROUP = [
        'in-progress'     => 'active',
        'ready-for-agent' => 'ready',
        'needs-info'      => 'needs-info',
        'ready-for-human' => 'human',
        'needs-triage'    => 'triage',
        'done'            => 'closed',
        'wontfix'         => 'closed'
    ];

    public string $directory;

    /**
     * Constructs Planning
     */
    public function __construct(public string $root)
    {
        $this->directory = $root.'/planning';
    }

    /**
     * Reads UTF-8 Markdown without rewriting line endings
     */
    public static function readMarkdown(string $path): string
    {
        $text = Native::read($path);
        Native::require(preg_match('//u', $text) === 1, 'Invalid UTF-8 Markdown: '.$path);

        return $text;
    }

    /**
     * Parses flat planning metadata without modifying file bytes
     */
    public static function frontmatter(string $text): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        Native::require(
            preg_match('/\A---\n(.*?)\n---\n/s', $normalized, $header) === 1,
            'missing or unterminated frontmatter'
        );
        $values = [];
        foreach (explode("\n", $header[1]) as $line) {
            [$key, $value] = array_pad(explode(':', $line, 2), 2, null);
            $key = trim($key);
            Native::require(
                $value !== null && !array_key_exists($key, $values),
                'invalid or duplicate frontmatter line: '.$line
            );
            $values[$key] = trim($value);
        }

        return $values;
    }

    /**
     * Identifies link targets outside relative Markdown resolution
     */
    public static function external(string $path): bool
    {
        return preg_match('~^(?:/|https?:|mailto:)~', $path) === 1;
    }

    /**
     * Lists tracked and eligible untracked Markdown, excluding ignored scratch
     */
    public function markdown(): array
    {
        $files = array_unique(explode(
            "\0",
            $this->git(['ls-files', '--cached', '--others', '--exclude-standard', '-z', '--', '*.md'])
        ));
        sort($files, SORT_STRING);

        return array_values(array_filter(
            array_map(fn (string $name): string => $this->root.'/'.$name, $files),
            'is_file'
        ));
    }

    /**
     * Finds live and archived records, not templates or indexes
     */
    public function files(string $level): array
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $this->directory.'/'.$level,
            FilesystemIterator::SKIP_DOTS
        ));
        $files = [];
        foreach ($iterator as $entry) {
            if (
                $entry->isFile() && str_ends_with(
                    $entry->getFilename(),
                    '.md'
                ) && !str_starts_with($entry->getFilename(), '_')
                && !in_array($entry->getFilename(), ['README.md', 'BOARD.md'], true)
            ) {
                $files[] = $entry->getPathname();
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * Checks whether a record is inside the archive
     */
    public function archived(string $path): bool
    {
        return in_array('archive', explode('/', Native::relative($path, $this->directory)), true);
    }

    /**
     * Validates the portfolio or explicitly refreshes generated sections
     */
    public function check(bool $write): int
    {
        $errors = [];
        $records = $this->readRecords($errors);
        self::checkRelationships($records, $errors);
        foreach ($this->markdown() as $path) {
            if (str_starts_with(basename($path), '_')) {
                continue;
            }
            preg_match_all('~!?\[[^\]]*\]\(([^\s)]+)~', self::readMarkdown($path), $matches);
            foreach ($matches[1] as $target) {
                $destination = explode('#', $target, 2)[0];
                if (
                    str_ends_with(
                        $destination,
                        '.md'
                    ) && !self::external($destination) && !is_file(dirname($path).'/'.$destination)
                ) {
                    $errors[] = Native::relative($path, $this->root).': broken local Markdown link '.$target;
                }
            }
        }
        [$status] = Native::process(
            ['git', '-c', 'safe.directory='.$this->root, 'check-ignore', '-q', '.runs/planning-check'],
            $this->root,
            capture: true
        );
        if ($status !== 0) {
            $errors[] = '.runs/ must be gitignored';
        }
        $updates = [];
        if ($errors === []) {
            $updates = $this->completeParents($records);
            if (!$write && $updates !== []) {
                $errors[] = 'parent completion out of sync; run ./bin/planning-check --write';
            }
            foreach ($this->views($records) as $path => $sections) {
                $exists = file_exists($path);
                $original = $exists ? self::readMarkdown($path) : '# '.ucfirst(basename(dirname(
                    $path,
                    2
                )))." archive\n\n<!-- planning:records -->\n<!-- /planning:records -->\n";
                preg_match('/\r\n|\r|\n/', $original, $newline);
                $eol = $newline[0] ?? "\n";
                $text = $updates[$path] ?? $original;
                foreach ($sections as $name => $content) {
                    $start = "<!-- planning:$name -->";
                    $end = "<!-- /planning:$name -->";
                    if (
                        substr_count(
                            $text,
                            $start
                        ) !== 1 || substr_count($text, $end) !== 1 || strpos($text, $start) > strpos($text, $end)
                    ) {
                        $errors[] = Native::relative(
                            $path,
                            $this->root
                        ).': missing or duplicate generated markers for '.$name;
                        continue;
                    }
                    $text = substr(
                        $text,
                        0,
                        strpos($text, $start) + strlen($start)
                    ).$eol.str_replace("\n", $eol, $content).$eol.substr($text, strpos($text, $end));
                }
                if ($text !== $original || !$exists) {
                    $updates[$path] = $text;
                    if (!$write) {
                        $errors[] = Native::relative(
                            $path,
                            $this->root
                        ).': stale view; run ./bin/planning-check --write';
                    }
                }
            }
        }
        if ($errors !== []) {
            echo "Planning validation failed:\n- ".implode("\n- ", $errors)."\n";

            return 1;
        }
        foreach ($updates as $path => $text) {
            $this->write($path, $text);
        }
        $active = count(array_filter(
            $records,
            static fn (array $row): bool => !in_array($row[1]['status'], self::TERMINAL, true)
        ));
        printf(
            "Planning validation passed (offline): %d records, %d active; %d files refreshed\n",
            count($records),
            $active,
            count($updates)
        );

        return 0;
    }

    /**
     * Writes only a non-aliased file in the selected repository
     */
    public function write(string $path, string $text): void
    {
        Native::require(
            Native::beneath($path, $this->root) && Native::canonical($path) === $path,
            'Refusing aliased planning output: '.$path
        );
        $directory = dirname($path);
        Native::require(
            is_dir($directory) || mkdir($directory, 0777, true),
            'Cannot create planning directory: '.$directory
        );
        Native::require(file_put_contents($path, $text) === strlen($text), 'Cannot write planning output: '.$path);
    }

    /**
     * Reads the comma-separated TASK dependencies
     */
    private static function blockers(array $record): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $record['blocked_by'] ?? '')),
            static fn (string $id): bool => $id !== ''
        ));
    }

    /**
     * Reads the declared parent identifier
     */
    private static function parent(array $record): string
    {
        return ($record['ticket'] ?? '') ?: ($record['epic'] ?? '');
    }

    /**
     * Sorts records without truncating large decimal priorities
     */
    private static function priority(array $a, array $b): int
    {
        $first = $a[1]['order'] ?? '';
        $second = $b[1]['order'] ?? '';

        $byRank = ($first === '') <=> ($second === '') ?: strlen($first) <=> strlen($second);

        return $byRank ?: strcmp($first, $second) ?: strcmp($a[1]['id'], $b[1]['id']);
    }

    /**
     * Builds a relative Markdown link with a table-safe label
     */
    private static function link(string $source, string $destination, string $label): string
    {
        return '['.str_replace('|', '&#124;', $label).']('.Native::relative($destination, dirname($source)).')';
    }

    /**
     * Formats the ordered links to related records
     */
    private static function links(string $source, array $ids, array $records): string
    {
        return implode(
            ', ',
            array_map(static fn (string $id): string => self::link($source, $records[$id][0], $id), $ids)
        ) ?: '—';
    }

    /**
     * Builds a deterministic table of planning records
     */
    private static function table(string $source, array $rows, array $records): string
    {
        if ($rows === []) {
            return 'None.';
        }
        usort($rows, self::priority(...));
        $lines = [
            '| Order | ID | Title | Parent | Status | Blocked by | PR |',
            '| --- | --- | --- | --- | --- | --- | --- |'
        ];
        foreach ($rows as [$path, $data]) {
            $parent = self::parent($data);
            $cells = [($data['order'] ?? '') ?: '—', self::link(
                $source,
                $path,
                $data['id']
            ), str_replace('|', '&#124;', $data['title']),
                $parent !== '' ? self::link(
                    $source,
                    $records[$parent][0],
                    $parent.' — '.$records[$parent][1]['title']
                ) : '—',
                $data['status'], self::links($source, self::blockers($data), $records), ($data['pr'] ?? '') ?: '—'];
            $lines[] = '| '.implode(' | ', $cells).' |';
        }

        return implode("\n", $lines);
    }

    /**
     * Finds blockers that still prevent execution
     */
    private static function unresolved(array $record, array $records): array
    {
        return array_values(array_filter(
            self::blockers($record),
            static fn (string $id): bool => !in_array($records[$id][1]['status'], self::TERMINAL, true)
        ));
    }

    /**
     * Builds the shared Board and Roadmap execution summary
     */
    private static function routing(string $source, array $groups, array $records): string
    {
        $selected = ['human' => $groups['human'], 'needs-info' => $groups['needs-info']];
        if ($groups['active'] !== []) {
            $selected['active'] = $groups['active'];
        } elseif ($groups['ready'] !== []) {
            $selected['ready'] = [$groups['ready'][0]];
        } else {
            $selected['triage'] = array_slice($groups['triage'], 0, 1);
            $selected['waiting'] = array_slice($groups['waiting'], 0, 1);
        }
        $lines = ['| Route | TASK | Title | Status | Unresolved blockers |', '| --- | --- | --- | --- | --- |'];
        foreach ($selected as $group => $rows) {
            foreach ($rows as [$path, $data]) {
                $cells = [self::GROUPS[$group], self::link(
                    $source,
                    $path,
                    $data['id']
                ), str_replace('|', '&#124;', $data['title']),
                    $data['status'], self::links($source, self::unresolved($data, $records), $records)];
                $lines[] = '| '.implode(' | ', $cells).' |';
            }
        }
        if ($groups['active'] === [] && $groups['ready'] === []) {
            array_push($lines, '', 'No TASK is currently executable; unresolved work may remain.');
        }

        return implode("\n", $lines);
    }

    /**
     * Validates parent ownership, dependencies and cycles
     */
    private static function checkRelationships(array $records, array &$errors): void
    {
        foreach ($records as $id => [, $data]) {
            $type = explode('-', $id)[0];
            [$parentField, $prefix] = match ($type) {
                'TASK' => ['ticket', 'TICKET-'], 'TICKET' => ['epic', 'EPIC-'], default => ['', ''],
            };
            $kind = $data['kind'] ?? '';
            foreach (['epic', 'ticket'] as $field) {
                if ($field !== $parentField && array_key_exists($field, $data)) {
                    $errors[] = "$id: unexpected parent field $field";
                }
            }
            if ($type === 'TASK' && !in_array($kind, ['feature', 'bug', 'chore'], true)) {
                $errors[] = "$id: kind must be feature, bug, or chore";
            }
            if ($parentField !== '') {
                $parent = $data[$parentField] ?? '';
                $standalone = $type === 'TASK' && in_array(
                    $kind,
                    ['bug', 'chore'],
                    true
                ) && ($data[$parentField] ?? null) === '';
                if (!$standalone && (!str_starts_with($parent, $prefix) || !isset($records[$parent]))) {
                    $errors[] = "$id: missing or invalid $parentField parent '$parent'";
                } elseif (
                    in_array($records[$parent][1]['status'] ?? '', self::TERMINAL, true)
                    && !in_array($data['status'] ?? '', self::TERMINAL, true)
                ) {
                    $errors[] = "$id: unfinished child of terminal $parent";
                }
            }
            $blockers = self::blockers($data);
            if ($type !== 'TASK' && $blockers !== []) {
                $errors[] = "$id: executable blocked_by edges belong to TASKs";
            }
            foreach ($blockers as $blocker) {
                if (!str_starts_with($blocker, 'TASK-') || !isset($records[$blocker])) {
                    $errors[] = "$id: unknown or non-TASK blocker $blocker";
                }
            }
        }
        $state = [];
        $visit = static function (string $id) use (&$visit, &$state, &$errors, $records): void {
            if (($state[$id] ?? null) === 'visiting') {
                $errors[] = 'dependency cycle at '.$id;
            }
            if (isset($state[$id]) || !isset($records[$id])) {
                return;
            }
            $state[$id] = 'visiting';
            foreach (self::blockers($records[$id][1]) as $blocker) {
                $visit($blocker);
            }
            $state[$id] = 'visited';
        };
        foreach (array_keys($records) as $id) {
            $visit((string) $id);
        }
    }

    /**
     * Reads an offline Git planning inventory
     */
    private function git(array $args): string
    {
        [
            $status,
            $output
        ] = Native::process(['git', '-c', 'safe.directory='.$this->root, ...$args], $this->root, capture: true);
        Native::require($status === 0, 'Cannot read Git planning inputs');

        return $output;
    }

    /**
     * Builds index, child, routing and frontier sections from the records
     */
    private function views(array $records): array
    {
        $live = array_filter($records, fn (array $row): bool => !$this->archived($row[0]));
        $views = [];
        foreach (self::LEVELS as $directory => $prefix) {
            $index = $this->directory.'/'.$directory.'/README.md';
            $archive = $this->directory.'/'.$directory.'/archive/README.md';
            $kind = static fn (string $id): bool => str_starts_with($id, $prefix.'-');
            $views[$index] = ['records' => self::table(
                $index,
                array_filter($live, $kind, ARRAY_FILTER_USE_KEY),
                $records
            )];
            $archived = array_filter(array_diff_key($records, $live), $kind, ARRAY_FILTER_USE_KEY);
            if ($archived !== [] || file_exists($archive)) {
                $views[$archive] = ['records' => self::table($archive, $archived, $records)];
            }
        }
        $groups = array_fill_keys(array_keys(self::GROUPS), []);
        $tasks = [];
        $frontier = [];
        $epics = [];
        $roadmap = $this->directory.'/ROADMAP.md';
        foreach ($live as $id => [$path, $data]) {
            if (str_starts_with($id, 'TASK-')) {
                $tasks[] = [$path, $data];
                continue;
            }
            if (str_starts_with($id, 'EPIC-')) {
                $epics[] = [$path, $data];
            }
            $children = array_filter($records, static fn (array $row): bool => self::parent($row[1]) === $id);
            $views[$path] = ['children' => self::table($path, $children, $records)];
            if ($children === [] && !in_array($data['status'], self::TERMINAL, true)) {
                $frontier[] = '- '.self::link($roadmap, $path, $id.' — '.$data['title']).': Needs decomposition.';
            }
        }
        usort($tasks, self::priority(...));
        foreach ($tasks as $row) {
            if (in_array($row[1]['status'], self::TERMINAL, true)) {
                continue;
            }
            $group = self::STATUS_GROUP[$row[1]['status']];
            $groups[$group === 'ready' && self::unresolved($row[1], $records) !== [] ? 'waiting' : $group][] = $row;
        }
        $board = $this->directory.'/tasks/BOARD.md';
        $sections = [];
        foreach (array_filter($groups) as $group => $rows) {
            $sections[] = '## '.self::GROUPS[$group]."\n\n".self::table($board, $rows, $records);
        }
        $views[$board]['board'] = $sections === [] ? 'No open TASKs.' : implode("\n\n", $sections);
        $views[$roadmap] = [
            'epics'     => self::table($roadmap, $epics, $records),
            'frontier'  => implode("\n", $frontier) ?: 'None.',
            'execution' => self::routing($roadmap, $groups, $records)
        ];

        return $views;
    }

    /**
     * Computes bottom-up completion while preserving other metadata and prose
     */
    private function completeParents(array &$records): array
    {
        $updates = [];
        foreach (['TICKET-' => 'ticket', 'EPIC-' => 'epic'] as $kind => $field) {
            foreach ($records as $id => [$path, $data]) {
                if (
                    !str_starts_with(
                        $id,
                        $kind
                    ) || $this->archived($path) || in_array($data['status'], self::TERMINAL, true)
                ) {
                    continue;
                }
                $statuses = [];
                foreach ($records as [, $child]) {
                    if (($child[$field] ?? '') === $id) {
                        $statuses[] = $child['status'];
                    }
                }
                if ($statuses === [] || array_diff($statuses, self::TERMINAL) !== []) {
                    continue;
                }
                $status = in_array('done', $statuses, true) ? 'done' : 'wontfix';
                $text = self::readMarkdown($path);
                [
                    $header,
                    $boundary,
                    $body
                ] = preg_split('/((?:\r\n|\r|\n)---(?:\r\n|\r|\n))/', $text, 2, PREG_SPLIT_DELIM_CAPTURE);
                $header = preg_replace_callback(
                    '/(?<=\n|\r)([^:\r\n]+):[^\r\n]*/',
                    static fn (array $m): string => trim($m[1]) === 'status' ? $m[1].': '.$status : $m[0],
                    $header
                );
                $planned = $header.$boundary.$body;
                $data['status'] = $status;
                Native::require(
                    self::frontmatter($planned) === $data,
                    Native::relative($path, $this->root).': planned parent closure changed unexpected metadata'
                );
                $updates[$path] = $planned;
                $records[$id][1] = $data;
            }
        }

        return $updates;
    }

    /**
     * Reads records and accumulates local metadata errors
     */
    private function readRecords(array &$errors): array
    {
        $records = [];
        foreach (self::LEVELS as $directory => $prefix) {
            foreach ($this->files($directory) as $path) {
                $name = Native::relative($path, $this->root);
                try {
                    $data = self::frontmatter(self::readMarkdown($path));
                } catch (RuntimeException $error) {
                    $errors[] = "$name: ".$error->getMessage();
                    continue;
                }
                $id = $data['id'] ?? '';
                if (!preg_match('/^'.$prefix.'-([0-9]{5})$/D', $id, $match)) {
                    $errors[] = "$name: invalid id $id";
                } elseif (basename($path) !== $match[1].'-'.$prefix.'.md') {
                    $errors[] = "$name: filename does not match $id";
                }
                if (isset($records[$id])) {
                    $errors[] = "duplicate id: $id";
                }
                $checks = [
                    'invalid status'                   => isset(self::STATUS_GROUP[$data['status'] ?? '']),
                    'missing title'                    => ($data['title'] ?? '') !== '',
                    'order must be a positive integer' => ($data['order'] ?? '') === '' || preg_match(
                        '/^[1-9][0-9]*$/D',
                        $data['order']
                    ),
                    'pr must be a full PR URL'         => ($data['pr'] ?? '') === '' || preg_match(
                        '~^https://[^\s|]+/pull/[0-9]+$~D',
                        $data['pr']
                    ),
                    'archived record is not terminal'  => !$this->archived($path) || in_array(
                        $data['status'] ?? '',
                        self::TERMINAL,
                        true
                    ),
                    'obsolete prd parent field'        => !isset($data['prd'])
                ];
                foreach ($checks as $problem => $valid) {
                    if (!$valid) {
                        $errors[] = "$name: $problem";
                    }
                }
                $records[$id] = [$path, $data];
            }
        }

        return $records;
    }
}
