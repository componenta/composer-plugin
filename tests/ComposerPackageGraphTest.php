<?php

declare(strict_types=1);

use Componenta\ComposerPlugin\ComponentaPlugin;
use Composer\Composer;
use Composer\Factory;
use Composer\IO\NullIO;
use Composer\Package\AliasPackage;
use Composer\Package\CompletePackage;
use Composer\Package\Link;
use Composer\Plugin\CommandEvent;
use Composer\Plugin\PluginEvents;
use Composer\Script\Event;
use Composer\Script\ScriptEvents;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\VersionParser;
use Composer\Util\Platform;
use PHPUnit\Framework\Assert;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;

function graphPackage(string $name, string $provider, string $version = '1.0.0.0'): CompletePackage
{
    $package = new CompletePackage($name, $version, $version);
    $package->setExtra(['componenta' => ['config-providers' => [$provider]]]);
    return $package;
}

function graphLink(string $source, string $target, string $constraint, string $description = 'requires'): Link
{
    return new Link($source, $target, (new VersionParser())->parseConstraints($constraint), $description, $constraint);
}

function graphComposer(string $directory, array $extra = [], array $require = [], array $requireDev = []): Composer
{
    return Factory::create(new NullIO(), [
        'name' => 'example/application',
        'require' => $require,
        'require-dev' => $requireDev,
        'config' => ['vendor-dir' => $directory . '/vendor'],
        'extra' => $extra,
    ], true, true);
}

function runProviderGraph(Composer $composer, bool $devMode): void
{
    $io = new NullIO();
    $plugin = new ComponentaPlugin();
    $plugin->activate($composer, $io);
    $plugin->generateProviders(new Event(ScriptEvents::POST_AUTOLOAD_DUMP, $composer, $io, $devMode));
}

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/componenta-graph-' . bin2hex(random_bytes(8));
    mkdir($this->directory);
    $this->file = $this->directory . '/providers.php';
});

afterEach(function (): void {
    if (is_file($this->file)) {
        unlink($this->file);
    }
    rmdir($this->directory);
});

it('orders compatible replacers and virtual providers before dependent packages', function (): void {
    $composer = graphComposer($this->directory, ['componenta' => ['config-providers-file' => $this->file]]);
    $feature = graphPackage('example/feature', 'Example\\Feature');
    $feature->setRequires([
        'example/contract' => graphLink('example/feature', 'example/contract', '^2.0'),
        'example/legacy' => graphLink('example/feature', 'example/legacy', '^1.0'),
    ]);
    $provider = graphPackage('example/provider', 'Example\\Provider');
    $provider->setProvides(['example/contract' => graphLink('example/provider', 'example/contract', '2.0', 'provides')]);
    $replacer = graphPackage('example/replacer', 'Example\\Replacer');
    $replacer->setReplaces(['example/legacy' => graphLink('example/replacer', 'example/legacy', '1.0', 'replaces')]);
    $incompatible = graphPackage('example/incompatible', 'Example\\Incompatible');
    $incompatible->setProvides(['example/contract' => graphLink('example/incompatible', 'example/contract', '1.0', 'provides')]);
    $repository = $composer->getRepositoryManager()->getLocalRepository();
    foreach ([$feature, $provider, $replacer, $incompatible] as $package) {
        $repository->addPackage($package);
    }

    runProviderGraph($composer, true);
    expect(require $this->file)->toBe(['Example\\Incompatible', 'Example\\Provider', 'Example\\Replacer', 'Example\\Feature']);
});

it('resolves dependency constraints against Composer version aliases', function (): void {
    $composer = graphComposer($this->directory, ['componenta' => ['config-providers-file' => $this->file]]);
    $feature = graphPackage('example/a-feature', 'Example\\Feature');
    $feature->setRequires(['example/z-dependency' => graphLink('example/a-feature', 'example/z-dependency', '^2.0@dev')]);
    $dependency = graphPackage('example/z-dependency', 'Example\\Dependency', 'dev-main');
    $repository = $composer->getRepositoryManager()->getLocalRepository();
    $repository->addPackage($feature);
    $repository->addPackage($dependency);

    runProviderGraph($composer, true);
    expect(require $this->file)->toBe(['Example\\Feature', 'Example\\Dependency']);

    $repository->addPackage(new AliasPackage($dependency, '2.0.9999999.9999999-dev', '2.0.x-dev'));
    runProviderGraph($composer, true);
    expect(require $this->file)->toBe(['Example\\Dependency', 'Example\\Feature']);
});

it('switches the manifest between dev and no-dev autoload modes', function (): void {
    $composer = graphComposer(
        $this->directory,
        ['componenta' => ['config-providers-file' => $this->file, 'config-providers' => ['Example\\Root']]],
        ['example/runtime' => '*'],
        ['example/development' => '*'],
    );
    $repository = $composer->getRepositoryManager()->getLocalRepository();
    $repository->addPackage(graphPackage('example/runtime', 'Example\\Runtime'));
    $repository->addPackage(graphPackage('example/development', 'Example\\Development'));
    $repository->setDevPackageNames(['example/development']);

    runProviderGraph($composer, true);
    expect(require $this->file)->toBe(['Example\\Development', 'Example\\Runtime', 'Example\\Root']);

    runProviderGraph($composer, false);
    expect(require $this->file)->toBe(['Example\\Runtime', 'Example\\Root']);

    runProviderGraph($composer, true);
    expect(require $this->file)->toBe(['Example\\Development', 'Example\\Runtime', 'Example\\Root']);
});

it('uses the Composer legacy reachability fallback for missing dev package metadata', function (): void {
    $composer = graphComposer(
        $this->directory,
        ['componenta' => ['config-providers-file' => $this->file]],
        ['example/runtime' => '*'],
        ['example/development' => '*'],
    );
    $repository = $composer->getRepositoryManager()->getLocalRepository();
    $repository->addPackage(graphPackage('example/runtime', 'Example\\Runtime'));
    $repository->addPackage(graphPackage('example/development', 'Example\\Development'));
    $repository->setDevPackageNames([]);

    runProviderGraph($composer, false);
    expect(require $this->file)->toBe(['Example\\Runtime']);
});

it('does not generate a default manifest for an unrelated project', function (): void {
    $cwd = getcwd();
    chdir($this->directory);
    try {
        $composer = graphComposer($this->directory);
        runProviderGraph($composer, true);
        expect(file_exists($this->directory . '/config/componenta-providers.php'))->toBeFalse();
    } finally {
        chdir($cwd);
        // Leave a failing regression test clean as well.
        if (is_file($this->directory . '/config/componenta-providers.php')) {
            unlink($this->directory . '/config/componenta-providers.php');
            rmdir($this->directory . '/config');
        }
    }
});

it('rejects an explicitly null output path without creating a file', function (): void {
    $composer = graphComposer($this->directory, ['componenta' => ['config-providers-file' => null]]);
    expect(fn() => runProviderGraph($composer, true))->toThrow(UnexpectedValueException::class);
    expect(file_exists($this->file))->toBeFalse();
});

it('resolves self.version requirements rewritten by the dependent package alias', function (): void {
    $composer = graphComposer($this->directory, ['componenta' => ['config-providers-file' => $this->file]]);
    $feature = graphPackage('example/a-feature', 'Example\\Feature', 'dev-main');
    $feature->setRequires(['example/z-dependency' => new Link(
        'example/a-feature', 'example/z-dependency', new Constraint('==', 'dev-main'), 'requires', 'self.version',
    )]);
    $dependency = graphPackage('example/z-dependency', 'Example\\Dependency', '2.0.9999999.9999999-dev');
    $repository = $composer->getRepositoryManager()->getLocalRepository();
    $repository->addPackage($feature);
    $repository->addPackage($dependency);

    runProviderGraph($composer, true);
    expect(require $this->file)->toBe(['Example\\Feature', 'Example\\Dependency']);

    $repository->addPackage(new AliasPackage($feature, '2.0.9999999.9999999-dev', '2.0.x-dev'));
    runProviderGraph($composer, true);
    expect(require $this->file)->toBe(['Example\\Dependency', 'Example\\Feature']);
});

it('resolves relative provider output from the logical project directory of a symlinked composer file', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        Assert::markTestSkipped('Symlink privileges vary on Windows');
    }

    $metadata = $this->directory . '/metadata';
    mkdir($metadata);
    $manifest = $metadata . '/composer.json';
    file_put_contents($manifest, json_encode([
        'name' => 'example/application',
        'config' => ['vendor-dir' => $this->directory . '/vendor'],
        'extra' => ['componenta' => [
            'config-providers-file' => 'providers.php',
            'config-providers' => ['Example\\RootProvider'],
        ]],
    ], JSON_THROW_ON_ERROR));
    $link = $this->directory . '/composer.json';
    symlink($manifest, $link);

    $cwd = getcwd();
    $previous = Platform::getEnv('COMPOSER');
    try {
        chdir($this->directory);
        Platform::putEnv('COMPOSER', 'composer.json');
        $composer = Factory::create(new NullIO(), $link, true, true);
        runProviderGraph($composer, true);
        expect(is_file($this->file))->toBeTrue()
            ->and(is_file($metadata . '/providers.php'))->toBeFalse();
        expect(require $this->file)->toBe(['Example\\RootProvider']);
    } finally {
        chdir($cwd);
        if ($previous === false) {
            Platform::clearEnv('COMPOSER');
        } else {
            Platform::putEnv('COMPOSER', $previous);
        }
        if (is_file($metadata . '/providers.php')) {
            unlink($metadata . '/providers.php');
        }
        unlink($link);
        unlink($manifest);
        rmdir($metadata);
    }
});

it('skips only final install events in non-installing command modes and resets on a subsequent command', function (): void {
    $composer = graphComposer(
        $this->directory,
        ['componenta' => ['config-providers-file' => $this->file]],
        [],
        ['example/development' => '*'],
    );
    $repository = $composer->getRepositoryManager()->getLocalRepository();
    $repository->addPackage(graphPackage('example/development', 'Example\\Development'));
    $repository->setDevPackageNames(['example/development']);
    $io = new NullIO();
    $plugin = new ComponentaPlugin();
    $plugin->activate($composer, $io);
    $plugin->generateProviders(new Event(ScriptEvents::POST_AUTOLOAD_DUMP, $composer, $io, true));
    expect(require $this->file)->toBe(['Example\\Development']);

    foreach ([
        ['update', 'no-install', ScriptEvents::POST_UPDATE_CMD],
        ['install', 'download-only', ScriptEvents::POST_INSTALL_CMD],
    ] as [$command, $option, $eventName]) {
        $definition = new InputDefinition([new InputOption($option, null, InputOption::VALUE_NONE)]);
        $input = new ArrayInput(['--' . $option => true], $definition);
        $plugin->onCommand(new CommandEvent(PluginEvents::COMMAND, $command, $input, new NullOutput()));
        $plugin->generateProviders(new Event($eventName, $composer, $io, false));
        expect(require $this->file)->toBe(['Example\\Development']);
    }

    $plugin->generateProviders(new Event(ScriptEvents::POST_AUTOLOAD_DUMP, $composer, $io, false));
    expect(require $this->file)->toBe([]);

    $plugin->onCommand(new CommandEvent(
        PluginEvents::COMMAND, 'install', new ArrayInput([], new InputDefinition()), new NullOutput(),
    ));
    $plugin->generateProviders(new Event(ScriptEvents::POST_INSTALL_CMD, $composer, $io, true));
    expect(require $this->file)->toBe(['Example\\Development']);
});

it('keeps the manifest identical when Composer changes repository iteration order', function (): void {
    $extra = ['componenta' => ['config-providers-file' => $this->file]];
    $first = graphComposer($this->directory, $extra);
    $second = graphComposer($this->directory, $extra);
    $a = graphPackage('example/a', 'Example\\A');
    $b = graphPackage('example/b', 'Example\\B');
    $feature = graphPackage('example/feature', 'Example\\Feature');
    $feature->setRequires(['example/b' => graphLink('example/feature', 'example/b', '*')]);

    foreach ([$feature, $b, $a] as $package) {
        $first->getRepositoryManager()->getLocalRepository()->addPackage(clone $package);
    }
    foreach ([$a, $b, $feature] as $package) {
        $second->getRepositoryManager()->getLocalRepository()->addPackage(clone $package);
    }

    runProviderGraph($first, true);
    expect(require $this->file)->toBe(['Example\\A', 'Example\\B', 'Example\\Feature']);
    $contents = file_get_contents($this->file);
    touch($this->file, time() - 100);
    clearstatcache(true, $this->file);
    $mtime = filemtime($this->file);

    runProviderGraph($second, true);
    clearstatcache(true, $this->file);
    expect(file_get_contents($this->file))->toBe($contents)
        ->and(filemtime($this->file))->toBe($mtime);
});

it('restores persisted inline aliases without adding absent or differently versioned packages', function (): void {
    $composer = graphComposer($this->directory, ['componenta' => ['config-providers-file' => $this->file]]);
    $feature = graphPackage('example/a-feature', 'Example\\Feature');
    $feature->setRequires(['example/z-dependency' => graphLink('example/a-feature', 'example/z-dependency', '^2.0@dev')]);
    $dependency = graphPackage('example/z-dependency', 'Example\\Dependency', 'dev-main');
    $repository = $composer->getRepositoryManager()->getLocalRepository();
    $repository->addPackage($feature);
    $repository->addPackage($dependency);
    $vendor = $this->directory . '/vendor/composer';
    mkdir($vendor, 0775, true);
    $installed = $vendor . '/installed.php';

    try {
        file_put_contents($installed, '<?php return ' . var_export(['versions' => [
            'example/z-dependency' => ['version' => 'dev-other', 'reference' => null, 'aliases' => ['2.0.x-dev']],
            'example/absent' => ['version' => 'dev-main', 'reference' => null, 'aliases' => ['2.0.x-dev']],
        ]], true) . ';');
        runProviderGraph($composer, true);
        expect(require $this->file)->toBe(['Example\\Feature', 'Example\\Dependency']);

        file_put_contents($installed, '<?php return ' . var_export(['versions' => [
            'example/z-dependency' => ['version' => 'dev-main', 'reference' => 'stale', 'aliases' => ['2.0.x-dev']],
        ]], true) . ';');
        runProviderGraph($composer, true);
        expect(require $this->file)->toBe(['Example\\Feature', 'Example\\Dependency']);

        file_put_contents($installed, '<?php return ' . var_export(['versions' => [
            'example/z-dependency' => ['version' => 'dev-main', 'reference' => null, 'aliases' => ['2.0.x-dev']],
        ]], true) . ';');
        runProviderGraph($composer, true);
        expect(require $this->file)->toBe(['Example\\Dependency', 'Example\\Feature']);
    } finally {
        unlink($installed);
        rmdir($vendor);
        rmdir(dirname($vendor));
    }
});

it('preserves the previous manifest when installed version metadata is malformed', function (array $invalid): void {
    $composer = graphComposer($this->directory, ['componenta' => ['config-providers-file' => $this->file]]);
    $repository = $composer->getRepositoryManager()->getLocalRepository();
    $repository->addPackage(graphPackage('example/package', 'Example\\NewProvider'));
    $previous = "<?php return ['PreviousProvider'];\n";
    file_put_contents($this->file, $previous);
    $vendor = $this->directory . '/vendor/composer';
    mkdir($vendor, 0775, true);
    $installed = $vendor . '/installed.php';

    try {
        $record = $invalid + ['version' => '1.0.0.0', 'reference' => null, 'aliases' => []];
        $data = ['versions' => ['example/package' => $record]];
        file_put_contents($installed, '<?php return ' . var_export($data, true) . ';');

        expect(fn() => runProviderGraph($composer, true))->toThrow(UnexpectedValueException::class)
            ->and(file_get_contents($this->file))->toBe($previous);
    } finally {
        unlink($installed);
        rmdir($vendor);
        rmdir(dirname($vendor));
    }
})->with([
    'null aliases' => [['aliases' => null]],
    'non-list aliases' => [['aliases' => ['key' => '2.0.x-dev']]],
    'non-string alias' => [['aliases' => [42]]],
    'empty alias' => [['aliases' => ['']]],
    'non-string version' => [['version' => 1]],
    'empty version' => [['version' => '']],
    'null version' => [['version' => null]],
    'non-string reference' => [['reference' => false]],
]);

it('does not invent circular provider dependencies from native platform requirements', function (): void {
    $composer = graphComposer($this->directory, ['componenta' => ['config-providers-file' => $this->file]]);
    $core = graphPackage('example/core', 'Example\\Core');
    $core->setRequires(['ext-json' => graphLink('example/core', 'ext-json', '*')]);
    $polyfill = graphPackage('example/polyfill', 'Example\\Polyfill');
    $polyfill->setProvides(['ext-json' => graphLink('example/polyfill', 'ext-json', '*', 'provides')]);
    $polyfill->setRequires(['example/core' => graphLink('example/polyfill', 'example/core', '*')]);
    $repository = $composer->getRepositoryManager()->getLocalRepository();
    $repository->addPackage($polyfill);
    $repository->addPackage($core);

    runProviderGraph($composer, true);
    expect(require $this->file)->toBe(['Example\\Core', 'Example\\Polyfill']);
});

it('still orders an explicitly required polyfill package before its dependant', function (): void {
    $composer = graphComposer($this->directory, ['componenta' => ['config-providers-file' => $this->file]]);
    $feature = graphPackage('example/a-feature', 'Example\\Feature');
    $feature->setRequires(['example/z-polyfill' => graphLink('example/a-feature', 'example/z-polyfill', '*')]);
    $polyfill = graphPackage('example/z-polyfill', 'Example\\Polyfill');
    $polyfill->setProvides(['ext-json' => graphLink('example/z-polyfill', 'ext-json', '*', 'provides')]);
    $repository = $composer->getRepositoryManager()->getLocalRepository();
    $repository->addPackage($feature);
    $repository->addPackage($polyfill);

    runProviderGraph($composer, true);
    expect(require $this->file)->toBe(['Example\\Polyfill', 'Example\\Feature']);
});

it('rejects executable installed metadata without modifying an existing provider file', function (): void {
    $composer = graphComposer($this->directory, ['componenta' => ['config-providers-file' => $this->file]]);
    $repository = $composer->getRepositoryManager()->getLocalRepository();
    $repository->addPackage(graphPackage('example/package', 'Example\\Provider'));
    runProviderGraph($composer, true);
    $previous = file_get_contents($this->file);
    $vendor = $this->directory . '/vendor/composer';
    mkdir($vendor, 0775, true);
    $installed = $vendor . '/installed.php';
    $marker = $this->directory . '/executed';

    try {
        file_put_contents($installed, '<?php file_put_contents(' . var_export($marker, true)
            . ", 'executed'); return array('versions' => array());");
        expect(fn() => runProviderGraph($composer, true))->toThrow(UnexpectedValueException::class);
        expect(file_exists($marker))->toBeFalse()
            ->and(file_get_contents($this->file))->toBe($previous);
    } finally {
        if (is_file($marker)) {
            unlink($marker);
        }
        unlink($installed);
        rmdir($vendor);
        rmdir(dirname($vendor));
    }
});

it('restores root inline aliases after persisted alias metadata is lost during reinstall', function (): void {
    $composer = graphComposer(
        $this->directory,
        ['componenta' => ['config-providers-file' => $this->file]],
        ['example/z-dependency' => 'dev-main as 2.0.x-dev'],
    );
    $feature = graphPackage('example/a-feature', 'Example\\Feature');
    $feature->setRequires([
        'example/z-dependency' => graphLink('example/a-feature', 'example/z-dependency', '^2.0@dev'),
    ]);
    $dependency = graphPackage('example/z-dependency', 'Example\\Dependency', 'dev-main');
    $repository = $composer->getRepositoryManager()->getLocalRepository();
    $repository->addPackage($feature);
    $repository->addPackage($dependency);
    $definition = $composer->getPackage()->getAliases()[0];
    $vendor = $this->directory . '/vendor/composer';
    mkdir($vendor, 0775, true);
    $installed = $vendor . '/installed.php';

    try {
        file_put_contents($installed, '<?php return ' . var_export(['versions' => [
            'example/z-dependency' => ['version' => 'dev-main', 'reference' => null, 'aliases' => ['2.0.x-dev']],
        ]], true) . ';');
        runProviderGraph($composer, true);
        expect(require $this->file)->toBe(['Example\\Dependency', 'Example\\Feature']);

        // Reinstall writes canonical package records without the inline alias.
        file_put_contents($installed, '<?php return ' . var_export(['versions' => [
            'example/z-dependency' => ['version' => 'dev-main', 'reference' => null, 'aliases' => []],
        ]], true) . ';');
        runProviderGraph($composer, true);
        expect(require $this->file)->toBe(['Example\\Dependency', 'Example\\Feature']);

        $composer->getPackage()->setAliases([array_replace($definition, ['version' => 'dev-other'])]);
        runProviderGraph($composer, true);
        expect(require $this->file)->toBe(['Example\\Feature', 'Example\\Dependency']);

        $composer->getPackage()->setAliases([array_replace($definition, ['package' => 'example/missing'])]);
        runProviderGraph($composer, true);
        expect(require $this->file)->toBe(['Example\\Feature', 'Example\\Dependency']);

        $composer->getPackage()->setAliases([$definition]);
        $repository->setDevPackageNames(['example/z-dependency']);
        runProviderGraph($composer, false);
        expect(require $this->file)->toBe(['Example\\Feature']);
    } finally {
        unlink($installed);
        rmdir($vendor);
        rmdir(dirname($vendor));
    }
});
