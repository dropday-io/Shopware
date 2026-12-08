<?php declare(strict_types=1);

use Shopware\Core\TestBootstrapper;

/*
 * Boots Shopware's test kernel with this plugin installed and active.
 *
 * The plugin lives in custom/plugins/DropdayShopware of a Shopware installation (the dockware
 * containers in docker-compose.yml mount it there), so the project root is found by walking up
 * to the installation's vendor/ directory. The first run creates the `<db>_test` database; set
 * FORCE_INSTALL=1 to recreate it.
 */

$projectRoot = $_SERVER['PROJECT_ROOT'] ?? dirname(__DIR__, 4);
$bootstrapperFile = $projectRoot . '/vendor/shopware/core/TestBootstrapper.php';

if (!is_file($bootstrapperFile)) {
    fwrite(STDERR, sprintf(
        "Shopware's TestBootstrapper was not found at %s.\nRun the tests inside a Shopware installation, e.g. `make test`.\n",
        $bootstrapperFile
    ));
    exit(1);
}

$_SERVER['PROJECT_ROOT'] = $_ENV['PROJECT_ROOT'] = $projectRoot;

require_once $bootstrapperFile;

$classLoader = (new TestBootstrapper())
    ->setProjectDir($projectRoot)
    ->addCallingPlugin(dirname(__DIR__) . '/composer.json')
    ->addActivePlugins('DropdayShopware')
    ->setForceInstallPlugins(true)
    ->bootstrap()
    ->getClassLoader();

$classLoader->addPsr4('Dropday\\Shopware\\Tests\\', __DIR__);
