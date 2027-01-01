<?php

declare(strict_types=1);

use App\Adapter\Console\AccountMigrateCommand;
use App\Adapter\Console\AccountPolicyCommand;
use App\Adapter\Console\BootstrapInvitationCommand;
use App\Adapter\Console\BootstrapSuperAdminCommand;
use App\Adapter\Console\DeliverInvitationsCommand;
use App\Adapter\Container\AccountConsoleProvider;
use Symfony\Component\Console\Command\LazyCommand;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Yiisoft\Yii\Console\Application;
use Yiisoft\Yii\Console\Command\Serve;
use Yiisoft\Yii\Console\CommandLoader;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__).'/vendor/autoload.php';

$application = new Application();
$container = new Container(ContainerConfig::create()->withProviders([
    new AccountConsoleProvider(
        static fn (string $path): string|false => @file_get_contents(dirname(__DIR__).'/'.$path),
        getenv('YII_ACCOUNT_ORIGIN')
    )
]));
$application->setCommandLoader(new CommandLoader($container, ['serve' => Serve::class]));
$application->addCommand(new LazyCommand(
    'account:migrate',
    [],
    'Run forward account database migrations.',
    false,
    static fn (): AccountMigrateCommand => $container->get(AccountMigrateCommand::class)
));
$application->addCommand(new LazyCommand(
    'account:policy',
    [],
    'Preview or apply the versioned managed account policy.',
    false,
    static fn (): AccountPolicyCommand => $container->get(AccountPolicyCommand::class)
));
$application->addCommand(new LazyCommand(
    BootstrapSuperAdminCommand::NAME,
    [],
    'Prepare one pending Super Admin; does not send mail.',
    false,
    static fn (): BootstrapSuperAdminCommand => $container->get(BootstrapSuperAdminCommand::class)
));
$application->addCommand(new LazyCommand(
    BootstrapInvitationCommand::NAME,
    [],
    'Inspect or recover the current bootstrap invitation.',
    false,
    static fn (): BootstrapInvitationCommand => $container->get(BootstrapInvitationCommand::class)
));
$application->addCommand(new LazyCommand(
    'account:deliver-invitations',
    [],
    'Attempt one bounded batch of committed invitation deliveries to local Mailpit.',
    false,
    static fn (): DeliverInvitationsCommand => $container->get(DeliverInvitationsCommand::class)
));
$application->run();
