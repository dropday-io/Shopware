<?php declare(strict_types=1);

namespace Dropday\Shopware\Tests\Integration;

use Dropday\Shopware\Tests\Integration\Fixture\DropdayFixturesTrait;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;

/**
 * Base class for the plugin's integration tests: boots Shopware's test kernel and runs every
 * test in a database transaction that is rolled back afterwards.
 */
abstract class DropdayTestCase extends TestCase
{
    use IntegrationTestBehaviour;
    use DropdayFixturesTrait;

    /**
     * Shopware 6.5's test behaviours call the PHPUnit 9 method getName(), which PHPUnit 10+
     * replaced with name(). Shopware 6.6+ no longer call it.
     */
    public function getName(bool $withDataSet = true): string
    {
        if (method_exists(TestCase::class, 'name')) {
            return $this->name();
        }

        return (string) parent::getName($withDataSet);
    }
}
