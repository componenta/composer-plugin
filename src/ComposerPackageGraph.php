<?php

declare(strict_types=1);

namespace Componenta\ComposerPlugin;

use Composer\Composer;
use Composer\Package\AliasPackage;
use Composer\Package\BasePackage;
use Composer\Package\PackageInterface;
use Composer\Repository\PlatformRepository;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\VersionParser;
use UnexpectedValueException;

/** @internal */
final readonly class ComposerPackageGraph
{
    /** @return list<class-string> */
    public function collect(Composer $composer, bool $devMode): array
    {
        $root = $composer->getPackage();
        $repository = $composer->getRepositoryManager()->getLocalRepository();
        $packages = [$root->getName() => $root];

        foreach ($repository->getCanonicalPackages() as $package) {
            if (isset($packages[$package->getName()])) {
                throw new UnexpectedValueException('Duplicate Composer package "' . $package->getName() . '".');
            }
            $packages[$package->getName()] = $package;
        }

        if (!$devMode) {
            $devNames = $repository->getDevPackageNames();
            if ($devNames !== []) {
                $packages = array_diff_key($packages, array_fill_keys($devNames, true));
                $packages = [$root->getName() => $root] + $packages;
            } else {
                $packages = $this->filterLegacyProductionPackages($root, $packages);
            }
        }

        // Composer serializes installed.json in name order, whereas its in-memory
        // repository can reflect installation order. Normalize the ordering
        // input (but keep Composer's original filtering behavior above).
        unset($packages[$root->getName()]);
        ksort($packages, SORT_STRING);
        $packages = [$root->getName() => $root] + $packages;

        // Aliases are additional version candidates, not separate provider records.
        $candidates = array_values($packages);
        $aliasVersions = [];
        foreach ($repository->getPackages() as $package) {
            if ($package instanceof AliasPackage && isset($packages[$package->getName()])) {
                $candidates[] = $package;
                $aliasVersions[$package->getName()][$package->getVersion()] = true;
            }
        }
        foreach ($this->additionalAliases($composer, $packages, $aliasVersions) as $alias) {
            $candidates[] = $alias;
        }
        if ($root instanceof AliasPackage) {
            $candidates[] = $root->getAliasOf();
        }

        $direct = [];
        $virtual = [];
        $requirements = [];
        foreach ($candidates as $package) {
            $name = $package->getName();
            $direct[$name][$name][] = new Constraint('==', $package->getVersion());
            $links = array_values($package->getRequires());
            if ($name === $root->getName() && $devMode) {
                $links = [...$links, ...array_values($package->getDevRequires())];
            }
            foreach ($links as $link) {
                // The canonical record and its aliases can express different
                // self.version constraints for the same requirement.
                $requirements[$name][$link->getTarget()][] = $link->getConstraint();
            }
            foreach ([...array_values($package->getProvides()), ...array_values($package->getReplaces())] as $link) {
                $virtual[$link->getTarget()][$name][] = $link->getConstraint();
            }
        }

        $requires = [];
        $metadata = [];
        foreach ($packages as $name => $package) {
            $metadata[] = new ProviderPackage($name, $package->getExtra());
            $dependencies = [];
            foreach ($requirements[$name] ?? [] as $target => $constraints) {
                // Platform requirements are not dependencies on a package's
                // configuration providers, even when a polyfill advertises them.
                if (PlatformRepository::isPlatformPackage($target)) {
                    continue;
                }

                $matches = $this->matchingPackages($constraints, $direct[$target] ?? []);
                if ($matches === []) {
                    $matches = $this->matchingPackages($constraints, $virtual[$target] ?? []);
                }

                // A package satisfying its own virtual requirement needs no edge.
                if (in_array($name, $matches, true)) {
                    continue;
                }
                foreach ($matches as $match) {
                    $dependencies[$match] = true;
                }
            }

            $requires[$name] = array_keys($dependencies);
        }

        return new ProviderManifest($metadata)->collect($requires);
    }

    /**
     * Composer's installed.json retains canonical packages, while its generated
     * installed.php retains the pretty versions of the actual installed aliases.
     * Rehydrate missing aliases without consulting a potentially newer lock file.
     * Reinstall can rewrite that metadata from canonical packages and lose inline
     * aliases. Root declarations are a fallback for the installed base version.
     *
     * @param array<string, PackageInterface> $packages
     * @param array<string, array<string, true>> $known
     * @return list<AliasPackage>
     */
    private function additionalAliases(Composer $composer, array $packages, array $known): array
    {
        $vendorDirectory = $composer->getConfig()->get('vendor-dir');
        if (!is_string($vendorDirectory)) {
            throw new UnexpectedValueException('Composer config "vendor-dir" must be a string.');
        }
        $file = $vendorDirectory . '/composer/installed.php';
        $records = new InstalledMetadataReader()->versions($file);
        $parser = new VersionParser();
        $aliases = [];
        $rootName = $composer->getPackage()->getName();
        foreach ($packages as $name => $package) {
            if ($name === $rootName || !($package instanceof BasePackage)) {
                continue;
            }

            $record = $records[$name] ?? null;
            if (!is_array($record) || ($record['version'] ?? null) !== $package->getVersion()) {
                continue;
            }

            $source = $package->getInstallationSource();
            $reference = $source === null ? null : ($source === 'source'
                ? $package->getSourceReference()
                : $package->getDistReference());
            $reference ??= ($package->getSourceReference() ?: $package->getDistReference()) ?: null;
            if (($record['reference'] ?? null) !== $reference) {
                continue;
            }

            $versions = $record['aliases'] ?? [];
            if (!is_array($versions) || !array_is_list($versions)) {
                throw new UnexpectedValueException(sprintf('Invalid Composer aliases for "%s".', $name));
            }

            foreach ($versions as $prettyVersion) {
                if (!is_string($prettyVersion)) {
                    throw new UnexpectedValueException(sprintf('Invalid Composer alias for "%s".', $name));
                }
                $version = $parser->normalize($prettyVersion);
                if ($version === $package->getVersion() || isset($known[$name][$version])) {
                    continue;
                }

                $known[$name][$version] = true;
                $aliases[] = new AliasPackage($package, $version, $prettyVersion);
            }
        }

        // A root inline alias describes an alternative version of an already
        // installed package; it must never introduce another package or version.
        foreach ($composer->getPackage()->getAliases() as $definition) {
            $name = $definition['package'];
            $package = $packages[$name] ?? null;
            if ($name === $rootName || !($package instanceof BasePackage)
                || $package->getVersion() !== $definition['version']) {
                continue;
            }

            $version = $definition['alias_normalized'];
            if ($version === $package->getVersion() || isset($known[$name][$version])) {
                continue;
            }

            $known[$name][$version] = true;
            $aliases[] = new AliasPackage($package, $version, $definition['alias']);
        }

        return $aliases;
    }

    /**
     * @param list<ConstraintInterface> $required
     * @param array<string, list<ConstraintInterface>> $candidates
     * @return list<string>
     */
    private function matchingPackages(array $required, array $candidates): array
    {
        $matches = [];
        foreach ($candidates as $name => $constraints) {
            foreach ($constraints as $constraint) {
                foreach ($required as $requirement) {
                    if ($requirement->matches($constraint)) {
                        $matches[] = $name;
                        continue 3;
                    }
                }
            }
        }
        return $matches;
    }

    /**
     * Composer falls back to root-require reachability when installed.json
     * does not contain a nonempty dev-package-names list. Mirror its
     * AutoloadGenerator::filterPackageMap eligibility rules here, including
     * the distinction between replacement traversal and provided names.
     *
     * @param array<string, PackageInterface> $packages
     * @return array<string, PackageInterface>
     */
    private function filterLegacyProductionPackages(PackageInterface $root, array $packages): array
    {
        $replacedBy = [];
        foreach ($packages as $name => $package) {
            if ($package === $root) {
                continue;
            }
            foreach ($package->getReplaces() as $link) {
                $replacedBy[$link->getTarget()] = $name;
            }
        }

        $included = [];
        $pending = [$root];
        while ($pending !== []) {
            $package = array_pop($pending);
            foreach ($package->getRequires() as $link) {
                $target = $link->getTarget();
                $target = $replacedBy[$target] ?? $target;
                if (isset($included[$target])) {
                    continue;
                }
                $included[$target] = true;
                if (isset($packages[$target]) && $packages[$target] !== $root) {
                    $pending[] = $packages[$target];
                }
            }
        }

        return array_filter($packages, static function (PackageInterface $package) use ($root, $included): bool {
            if ($package === $root) {
                return true;
            }
            foreach ($package->getNames() as $name) {
                if (isset($included[$name])) {
                    return true;
                }
            }
            return false;
        });
    }
}
