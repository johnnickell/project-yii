<?php

declare(strict_types=1);

use App\Adapter\Http\Account\AccountTransport;
use Yiisoft\Router\RouteCollection;

/**
 * Describes the account transport; path, method and operation ID come from the configured Yii routes.
 *
 * @return array<string, mixed>
 */
function accountDocument(RouteCollection $routes): array
{
    $ref = static fn (string $schema): array => ['$ref' => '#/components/schemas/'.$schema];
    $object = static fn (array $fields): array => [
        'type'                 => 'object',
        'required'             => array_keys($fields),
        'properties'           => $fields,
        'additionalProperties' => false
    ];
    $json = static fn (array $schema): array => ['application/json' => ['schema' => $schema]];
    $string = ['type' => 'string'];
    $integer = ['type' => 'integer'];
    $uuid = $string + ['format' => 'uuid'];
    $email = $string + ['format' => 'email', 'minLength' => 1, 'maxLength' => 254];
    $forms = $string + ['enum' => [
        'login', 'invitation_activation', 'password_reset_request', 'password_reset_completion', 'password_change'
    ]];
    $password = $string + ['writeOnly' => true, 'minLength' => 8, 'maxLength' => 128];
    $list = static fn (array $item): array => ['type' => 'array', 'items' => $item];
    $literal = static fn (string $value): array => ['type' => 'string', 'enum' => [$value]];
    $schemas = [
        'Access'          => $object(['access_token' => $string, 'issued_at' => $integer, 'expires_at' => $integer]),
        'ResetAccepted'   => $object(['accepted' => ['type' => 'boolean', 'enum' => [true]]]),
        'ResetCompleted'  => $object(['completed' => ['type' => 'boolean', 'enum' => [true]]]),
        'PasswordChanged' => $object(['changed' => ['type' => 'boolean', 'enum' => [true]]]),
        'Csrf'            => $object(['proof' => $string, 'expires_at' => $integer]),
        'Principal'       => $object([
            'user_id'     => $uuid,
            'email'       => $email,
            'roles'       => $list($ref('Fight.AccessControl.RoleName')),
            'permissions' => $list($ref('Fight.AccessControl.PermissionName'))
        ]),
        'Form'            => $object([
            'schema_version' => $integer + ['enum' => [1]],
            'form_name'      => $forms,
            'revision'       => $string + ['pattern' => '^[0-9a-f]{64}$'],
            'fields'         => ['type' => 'object', 'additionalProperties' => $ref('FormField')]
        ]),
        'FormField'       => $object([
            'client_field' => $string,
            'rules'        => $list($object([
                'type'       => $string + ['enum' => ['Required', 'Type', 'MinLength', 'MaxLength', 'Same']],
                'args'       => $list($string),
                'message'    => $string,
                'depends_on' => $list($string)
            ]))
        ]),
        'Fail'            => $object(['status' => $literal('fail'), 'data' => ['type' => 'object']]),
        'Error'           => array_replace($object([
            'status'  => $literal('error'),
            'message' => $string,
            'data'    => ['type' => ['object', 'null']]
        ]), ['required' => ['status', 'message']])
    ];
    $empty = ['type' => 'object', 'additionalProperties' => false];
    $bodies = [
        'account_activate'                => $object([
            'user_id'               => $uuid,
            'credential'            => $string + ['writeOnly' => true, 'minLength' => 1, 'maxLength' => 512],
            'password'              => $password,
            'password_confirmation' => $password
        ]),
        'account_login'                   => $object([
            'email'    => $email,
            'password' => array_replace($password, ['minLength' => 1]),
            'remember' => ['type' => 'boolean']
        ]),
        'account_refresh'                 => $empty,
        'account_logout'                  => $empty,
        'account_password_reset'          => $object(['email' => $email]),
        'account_password_reset_complete' => $object([
            'user_id'               => $uuid,
            'credential'            => $string + ['writeOnly' => true, 'minLength' => 1, 'maxLength' => 4096],
            'password'              => $password,
            'password_confirmation' => $password
        ]),
        'account_password_change'         => $object([
            'current_password'      => array_replace($password, ['minLength' => 1]),
            'password'              => $password,
            'password_confirmation' => $password
        ])
    ];
    $operations = [
        'account_csrf'                    => ['Issue a nonce-bound CSRF proof', 'Csrf', [400, 403], [200]],
        'account_form_schema'             => ['Read public form metadata', 'Form', [400, 403, 404], []],
        'account_activate'                => ['Activate an invitation', 'Access', [400, 403, 409, 422, 429], [200]],
        'account_login'                   => ['Sign in', 'Access', [400, 401, 403, 429], [200]],
        'account_me'                      => ['Read the current principal', 'Principal', [400, 401, 403], []],
        'account_refresh'                 => [
            'Rotate refresh credential', 'Access', [400, 401, 403, 409, 429], [200, 401, 500]
        ],
        'account_logout'                  => ['Sign out', null, [400, 403, 409, 429], [200, 409, 500]],
        'account_password_reset'          => ['Acknowledge a reset request', 'ResetAccepted', [400, 403, 429], []],
        'account_password_reset_complete' => [
            'Complete a password reset', 'ResetCompleted', [400, 403, 409, 422, 429], [200]
        ],
        'account_password_change'         => [
            'Change a password', 'PasswordChanged', [400, 401, 403, 409, 422, 429], [200]
        ]
    ];
    $descriptions = [
        200 => 'Success.',
        400 => 'Invalid input.',
        401 => 'Authentication required.',
        403 => 'Admission denied.',
        404 => 'Unknown form.',
        409 => 'State conflict; do not retry on the server.',
        422 => 'Password policy refused the submitted password.',
        429 => 'Request budget exhausted.',
        500 => 'Unexpected error; internal details are redacted.'
    ];
    $paths = [];
    $seen = [];
    foreach ($routes->getRoutes() as $route) {
        $id = $route->getData('name');
        if (!str_starts_with($id, 'account_')) {
            continue;
        }

        $methods = $route->getData('methods');
        $path = $route->getData('pattern');
        if (!isset($operations[$id]) || isset($seen[$id]) || count($methods) !== 1) {
            throw new RuntimeException('An account route lacks one unique documented operation.');
        }

        $method = strtolower($methods[0]);
        if (!in_array($method, ['get', 'post'], true) || isset($paths[$path][$method])) {
            throw new RuntimeException('Unsupported or duplicate account path and method.');
        }

        $seen[$id] = true;
        [$summary, $result, $failures, $cookies] = $operations[$id];
        $security = [];
        $parameters = [];
        if (isset($bodies[$id])) {
            $nonceSecurity = ['NonceCookie' => [], 'CsrfProof' => []];
            $security = $id === 'account_password_change' ? ['AccessBearer' => []] : $nonceSecurity;
            if ($id === 'account_refresh') {
                $security['RefreshCookie'] = [];
            }

            $parameters[] = [
                'name'        => 'Origin',
                'in'          => 'header',
                'required'    => true,
                'schema'      => $string + ['format' => 'uri'],
                'description' => 'Must exactly match the configured HTTPS origin.'
            ];
        } elseif ($id === 'account_me') {
            $security = ['AccessBearer' => []];
        } elseif ($id === 'account_form_schema') {
            $parameters[] = ['name' => 'formName', 'in' => 'path', 'required' => true, 'schema' => $forms];
        }

        $success = $result === null ? $ref('Fight.AccessControl.JSend.Success.Empty') : $object([
            'status' => $literal('success'),
            'data'   => $ref($result)
        ]);
        $responses = [];
        foreach ([200, ...$failures, 500] as $status) {
            $headers = ['Cache-Control' => ['description' => 'Includes no-store.', 'schema' => $string]];
            if ($status === 401) {
                $headers['WWW-Authenticate'] = ['description' => 'Bearer challenge.', 'schema' => $literal('Bearer')];
            } elseif ($status === 429) {
                $headers['Retry-After'] = ['description' => 'Delay in seconds when provided.', 'schema' => $integer];
            }

            if (in_array($status, $cookies, true)) {
                $description = match (true) {
                    $id === 'account_csrf' => 'Sets a nonce cookie only if a valid one was not presented.',
                    $id === 'account_logout' && $status !== 200 => 'Expires both cookies on post-admission failure.',
                    $id === 'account_password_reset_complete' => 'Expires both cookies only for a matching session.',
                    $id === 'account_password_change',
                    $id === 'account_logout', $status === 401 => 'Expires both cookies.',
                    $status === 500 => 'Expires both cookies on post-admission failure; does not assert revocation.',
                    $id === 'account_refresh' => 'Replaces only the refresh cookie.',
                    default => 'Replaces the nonce and refresh cookies.',
                };
                $headers['Set-Cookie'] = [
                    'description' => $description.' Host-only, Secure, HttpOnly, SameSite=Strict, Path=/api/v1/auth.',
                    'schema'      => $string
                ];
            }

            $schema = match ($status) {
                200 => $success,
                500 => $ref('Error'),
                default => $ref('Fail'),
            };
            $responses[$status] = [
                'description' => $descriptions[$status],
                'headers'     => $headers,
                'content'     => $json($schema)
            ];
        }

        $paths[$path][$method] = [
            'operationId' => $id,
            'summary'     => $summary,
            'tags'        => ['Account'],
            'security'    => $security === [] ? [] : [$security],
            ...($parameters === [] ? [] : ['parameters' => $parameters]),
            ...(isset($bodies[$id]) ? ['requestBody' => ['required' => true, 'content' => $json($bodies[$id])]] : []),
            'responses'   => $responses
        ];
    }

    if (count($seen) !== count($operations)) {
        throw new RuntimeException('A documented operation is absent from the configured account routes.');
    }

    ksort($paths);

    return [
        'openapi'    => '3.1.0',
        'info'       => ['title' => 'Project Yii Account API', 'version' => '1.0.0'],
        'tags'       => [['name' => 'Account']],
        'paths'      => $paths,
        'components' => [
            'schemas'         => $schemas,
            'securitySchemes' => [
                'AccessBearer'  => ['type' => 'http', 'scheme' => 'bearer'],
                'CsrfProof'     => ['type' => 'apiKey', 'name' => 'X-CSRF-Proof', 'in' => 'header'],
                'NonceCookie'   => ['type' => 'apiKey', 'name' => AccountTransport::NONCE_COOKIE, 'in' => 'cookie'],
                'RefreshCookie' => ['type' => 'apiKey', 'name' => '__Secure-yii_account_refresh', 'in' => 'cookie']
            ]
        ]
    ];
}

/**
 * Requires every emitted reference to resolve inside this document.
 *
 * @param array<string|int, mixed> $node
 * @param array<string|int, mixed> $document
 */
function checkReferences(array $node, array $document): void
{
    foreach ($node as $key => $value) {
        if ($key === '$ref') {
            if (!is_string($value) || !str_starts_with($value, '#/components/schemas/')) {
                throw new RuntimeException('Unexpected OpenAPI reference.');
            }

            $name = substr($value, strlen('#/components/schemas/'));
            if (!isset($document['components']['schemas'][$name])) {
                throw new RuntimeException('Unresolved OpenAPI schema reference.');
            }
        } elseif (is_array($value)) {
            checkReferences($value, $document);
        }
    }
}
