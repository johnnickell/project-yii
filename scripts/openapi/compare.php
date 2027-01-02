<?php

declare(strict_types=1);

use function YiiTooling\differences;
use function YiiTooling\operations;
use function YiiTooling\wire;

require dirname(__DIR__).'/Tooling/OpenApiComparison.php';

$digest = '3404c344ae8fd70a0d8f8eabffbe095b330031da824dc8acd5b31a6b6cca4e29';
set_error_handler(static function (int $level, string $message): never {
    throw new ErrorException($message, severity: $level);
});
try {
    $reference = file_get_contents($argv[1]);
    if (hash('sha256', $reference) !== $digest) {
        fwrite(STDERR, "Symfony snapshot digest differs from the pinned WF-003 SHA-256 ($digest).\n");
        exit(1);
    }
    $baseline = json_decode($reference, flags: JSON_THROW_ON_ERROR);
    $current = json_decode(file_get_contents($argv[2]), flags: JSON_THROW_ON_ERROR);
    if ($baseline->openapi !== '3.1.0' || $current->openapi !== '3.1.0') {
        throw new UnexpectedValueException('Expected OpenAPI 3.1.0');
    }
    // TASK-00058 adds a Yii operation outside the retained ten-operation comparison.
    $invitations = $current->paths->{'/invitations'};
    if (
        array_keys(get_object_vars($invitations)) !== ['post']
        || $invitations->post->operationId !== 'account_invite_pending_user'
    ) {
        throw new UnexpectedValueException('Expected the native Yii invitation issuance operation.');
    }
    unset($current->paths->{'/invitations'});
    $baseline->paths->{'/api/v1/validations/{formName}'}->get->parameters[0]->schema->enum[] = 'invitation_issuance';
    $baseline->components->schemas->Form->properties->form_name->enum[] = 'invitation_issuance';
    $expected = operations($baseline, true);
    $actual = operations($current, false);
    // WF-005 and TASK-00019: these admitted failures clear credentials without asserting revocation.
    $cookie = (object) ['schema' => (object) ['type' => 'string']];
    $expected->account_refresh->responses->{'500'}->headers->{'Set-Cookie'} = $cookie;
    foreach (['409', '500'] as $status) {
        $expected->account_logout->responses->{$status}->headers->{'Set-Cookie'} = $cookie;
    }
    $schemes = wire($baseline->components->securitySchemes, $baseline, named: true);
    $schemes->NonceCookie->name = '__Secure-yii_account_csrf';
    $schemes->RefreshCookie->name = '__Secure-yii_account_refresh';
    $failures = [
        ...differences($expected, $actual, 'operations'),
        ...differences($schemes, wire($current->components->securitySchemes, $current, named: true), 'securitySchemes'),
        ...differences($baseline->security ?? [], $current->security ?? [], 'globalSecurity')
    ];
    if ($failures !== []) {
        $count = count($failures);
        fwrite(STDERR, implode("\n", $failures)."\n");
        fwrite(STDERR, "WF-003 comparison found $count structured difference(s); not accepted as equivalent.\n");
        exit(1);
    }
    echo 'WF-003 comparison passed for ten operations (with approved Yii cookie names and ';
    echo "Set-Cookie on refresh 500 and logout 409 and 500).\n";
} catch (Throwable) {
    fwrite(STDERR, "Cannot compare the account export with the exact retained WF-003 snapshot.\n");
    exit(1);
}
