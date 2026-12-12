<?php

declare(strict_types=1);

namespace YiiTooling;

use RuntimeException;

/**
 * Class PlanningArchive
 */
final readonly class PlanningArchive
{
    /**
     * Constructs PlanningArchive
     */
    public function __construct(private Planning $planning)
    {
    }

    /**
     * Validates moves and changes files only on explicit apply
     */
    public function run(string $level, array $ids, bool $apply): int
    {
        $status = $this->planning->check(false);
        if ($status !== 0) {
            return $status;
        }
        try {
            $moves = $level === 'wayfinder' ? $this->wayfinderMoves($ids) : $this->recordMoves($level, $ids);
            foreach ($moves as $source => $destination) {
                Native::require(!Native::exists($destination), 'An archive destination already exists');
                Native::require(
                    Native::canonical($source) === $source && Native::canonical($destination) === $destination,
                    'Refusing aliased archive paths'
                );
            }
        } catch (RuntimeException $error) {
            fwrite(STDERR, 'Archive refused: '.$error->getMessage()."\n");

            return 2;
        }
        foreach ($moves as $source => $destination) {
            printf(
                "%s: %s -> %s\n",
                $apply ? 'Archive' : 'Would archive',
                Native::relative($source, $this->planning->root),
                Native::relative($destination, $this->planning->root)
            );
        }
        if (!$apply) {
            echo "Dry run only. Re-run with --apply after reviewing these moves.\n";

            return 0;
        }
        $rewrites = $this->rewrites($moves);
        foreach ($moves as $source => $destination) {
            $directory = dirname($destination);
            Native::require(
                is_dir($directory) || mkdir($directory, 0777, true),
                'Cannot create archive destination: '.$directory
            );
            Native::require(
                !Native::exists($destination) && rename($source, $destination),
                'Cannot move archive record: '.$source
            );
        }
        foreach ($rewrites as $path => $text) {
            $this->planning->write($path, $text);
        }
        $status = $this->planning->check(true);

        return $status === 0 ? $this->planning->check(false) : $status;
    }

    /**
     * Checks whether a Wayfinder document is closed
     */
    private static function closed(string $text): bool
    {
        return preg_match('/^\*\*Status:\*\*[^\S\r\n]*Closed[^\S\r\n]*\r?$/mi', $text) === 1;
    }

    /**
     * Reads the live and archived records at one level
     */
    private function records(string $level): array
    {
        $records = [];
        foreach ($this->planning->files($level) as $path) {
            $data = Planning::frontmatter(Planning::readMarkdown($path));
            $records[$data['id']] = [$path, $data];
        }

        return $records;
    }

    /**
     * Requires a terminal record before archive
     */
    private function terminal(string $path, array $record): void
    {
        Native::require(
            in_array($record['status'], Planning::TERMINAL, true),
            Native::relative($path, $this->planning->root).' is not terminal'
        );
    }

    /**
     * Computes exact record destinations after checking child status
     */
    private function recordMoves(string $level, array $ids): array
    {
        $records = $this->records($level);
        $childLevel = ['tickets' => ['tasks', 'ticket'], 'epics' => ['tickets', 'epic']][$level] ?? null;
        $children = $childLevel === null ? [] : $this->records($childLevel[0]);
        $moves = [];
        foreach ($ids as $id) {
            Native::require(isset($records[$id]), 'Unknown record: '.$id);
            [$path, $data] = $records[$id];
            Native::require(!$this->planning->archived($path), 'A selected record is already archived');
            $this->terminal($path, $data);
            foreach ($children as [$childPath, $childData]) {
                if (($childData[$childLevel[1]] ?? '') === $id) {
                    $this->terminal($childPath, $childData);
                }
            }
            $moves[$path] = $this->planning->directory.'/'.$level.'/archive/'.basename($path);
        }

        return $moves;
    }

    /**
     * Computes the moves for a closed map, its decisions and research
     */
    private function wayfinderMoves(array $ids): array
    {
        Native::require(count($ids) === 1, 'archive wayfinder accepts exactly one map name');
        $name = $ids[0];
        Native::require(
            $name === basename($name) && !in_array($name, ['.', '..'], true),
            'Use a Wayfinder map filename'
        );
        $filename = str_ends_with($name, '.md') ? $name : $name.'.md';
        $root = $this->planning->directory.'/wayfinder';
        $source = $root.'/'.$filename;
        Native::require(is_file($source), 'Unknown Wayfinder map: '.$name);
        $text = Planning::readMarkdown($source);
        $path = Native::relative($source, $this->planning->root);
        Native::require(self::closed($text), $path.' is not Closed');
        Native::require(
            preg_match('/^## Frontier\s*\n+None\./m', $text) === 1,
            $path.' still has a Wayfinder frontier'
        );
        preg_match_all('~\]\(tickets/(WF-[0-9]{3}[^)#/]+\.md)\)~', $text, $tickets);
        Native::require($tickets[1] !== [], $path.' has no linked decision tickets');
        Native::require(
            preg_match('~\]\(\.\./(?:epics|tickets|tasks)/~', $text) === 1,
            $path.' lacks a linked implementation handoff'
        );
        $moves = [$source => $root.'/archive/maps/'.$filename];
        foreach ($tickets[1] as $ticket) {
            $decision = $root.'/tickets/'.$ticket;
            Native::require(
                is_file($decision) && self::closed(Planning::readMarkdown($decision)),
                $path.' has unresolved decision tickets'
            );
            $moves[$decision] = $root.'/tickets/archive/'.$ticket;
            $research = substr($ticket, 0, -3).'-research.md';
            if (is_file($root.'/research/'.$research)) {
                $moves[$root.'/research/'.$research] = $root.'/research/archive/'.$research;
            }
        }

        return $moves;
    }

    /**
     * Computes link rewrites from the old and new document locations
     */
    private function rewrites(array $moves): array
    {
        $updates = [];
        foreach ($this->planning->markdown() as $source) {
            $destination = $moves[$source] ?? $source;
            $text = Planning::readMarkdown($source);
            $new = preg_replace_callback('~(!?\[[^\]]*\]\()([^\s)]+)(\))~', static function (array $match) use (
                $source,
                $destination,
                $moves
            ): string {
                [$target, $anchor] = array_pad(explode('#', $match[2], 2), 2, null);
                if ($target === '' || Planning::external($target)) {
                    return $match[0];
                }
                $old = Native::canonical(dirname($source).'/'.$target);
                $new = $moves[$old] ?? $old;
                if ($source === $destination && $old === $new) {
                    return $match[0];
                }

                return $match[1].Native::relative(
                    $new,
                    dirname($destination)
                ).($anchor === null ? '' : '#'.$anchor).$match[3];
            }, $text);
            Native::require(is_string($new), 'Cannot rewrite links: '.$source);
            if ($new !== $text) {
                Native::require(
                    Native::canonical($destination) === $destination,
                    'Refusing aliased planning output: '.$destination
                );
                $updates[$destination] = $new;
            }
        }

        return $updates;
    }
}
