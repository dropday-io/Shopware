<?php declare(strict_types=1);

namespace Dropday\Shopware\Command;

use Dropday\Shopware\Webhook\WebhookInstaller;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'dropday:webhook:install',
    description: 'Install the Dropday webhook that sends track and trace to this shop',
)]
class WebhookInstallCommand extends Command
{
    public function __construct(
        private readonly WebhookInstaller $installer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('recreate', null, InputOption::VALUE_NONE, 'Replace the webhooks in Dropday, which gives them new secrets')
            ->addOption('status', null, InputOption::VALUE_NONE, 'Only show the status, install nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $accounts = $input->getOption('status')
            ? $this->installer->status()
            : $this->installer->installAll((bool) $input->getOption('recreate'));

        if ($accounts === []) {
            $io->warning('No Dropday account is configured: set the account ID and API key first.');

            return Command::FAILURE;
        }

        $io->table(['Account', 'Installed', 'URL', 'Error'], array_map(
            static fn (array $account) => [$account['accountId'], $account['installed'] ? 'yes' : 'no', $account['url'] ?? '-', $account['error'] ?? ''],
            $accounts
        ));

        return array_filter($accounts, static fn (array $account) => !$account['installed']) === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
