<?php declare(strict_types=1);

namespace Dropday\Shopware\Command;

use Dropday\Shopware\Api\DropdayApiClient;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'dropday:test-connection',
    description: 'Test the connection to the Dropday API',
)]
class TestConnectionCommand extends Command
{
    public function __construct(
        private readonly DropdayApiClient $apiClient,
        private readonly EntityRepository $salesChannelRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'sales-channel',
                's',
                InputOption::VALUE_OPTIONAL,
                'Sales channel ID to test (defaults to the first storefront sales channel)',
            )
            ->addOption(
                'all',
                'a',
                InputOption::VALUE_NONE,
                'Test the connection for every sales channel',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('all')) {
            return $this->testAllSalesChannels($io);
        }

        return $this->testSingleSalesChannel($io, $input->getOption('sales-channel'));
    }

    private function testAllSalesChannels(SymfonyStyle $io): int
    {
        $io->title('Testing Dropday connection for all sales channels');

        $salesChannels = $this->salesChannelRepository
            ->search(new Criteria(), Context::createDefaultContext())
            ->getEntities();

        if ($salesChannels->count() === 0) {
            $io->error('No sales channels found.');

            return Command::FAILURE;
        }

        $exitCode = Command::SUCCESS;

        /** @var SalesChannelEntity $salesChannel */
        foreach ($salesChannels as $salesChannel) {
            $result = $this->apiClient->testConnection($salesChannel->getId());
            $this->outputResult($io, sprintf('%s (%s)', $salesChannel->getName(), $salesChannel->getId()), $result);

            if (!$result['success']) {
                $exitCode = Command::FAILURE;
            }
        }

        return $exitCode;
    }

    private function testSingleSalesChannel(SymfonyStyle $io, ?string $salesChannelId): int
    {
        if ($salesChannelId === null) {
            $salesChannelId = $this->resolveDefaultSalesChannelId($io);

            if ($salesChannelId === null) {
                return Command::FAILURE;
            }
        }

        $io->title(sprintf('Testing Dropday connection for sales channel: %s', $salesChannelId));

        $result = $this->apiClient->testConnection($salesChannelId);
        $this->outputResult($io, $salesChannelId, $result);

        return $result['success'] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Prefers a storefront-type sales channel (the common case), falling back to whichever
     * sales channel is returned first if none is explicitly typed as storefront.
     */
    private function resolveDefaultSalesChannelId(SymfonyStyle $io): ?string
    {
        $context = Context::createDefaultContext();

        $storefrontCriteria = (new Criteria())
            ->addFilter(new EqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_STOREFRONT))
            ->setLimit(1);

        /** @var SalesChannelEntity|null $salesChannel */
        $salesChannel = $this->salesChannelRepository->search($storefrontCriteria, $context)->getEntities()->first();

        if ($salesChannel === null) {
            /** @var SalesChannelEntity|null $salesChannel */
            $salesChannel = $this->salesChannelRepository
                ->search((new Criteria())->setLimit(1), $context)
                ->getEntities()
                ->first();
        }

        if ($salesChannel === null) {
            $io->error('No sales channel found. Please specify one with --sales-channel.');

            return null;
        }

        $io->note(sprintf('Using default sales channel: %s (%s)', $salesChannel->getName(), $salesChannel->getId()));

        return $salesChannel->getId();
    }

    private function outputResult(SymfonyStyle $io, string $identifier, array $result): void
    {
        if ($result['success']) {
            $io->success(sprintf('[%s] %s', $identifier, $result['message']));
        } else {
            $io->error(sprintf('[%s] %s', $identifier, $result['message']));
        }
    }
}
