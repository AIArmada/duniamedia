<?php

declare(strict_types=1);

namespace Tests\Feature;

use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

final class CommerceNativeContractTest extends TestCase
{
    public function test_consumer_inherits_native_signals_defaults(): void
    {
        foreach (['addressing', 'checkout', 'contacting', 'docs', 'inventory', 'orders', 'persons', 'products', 'promotions', 'signals', 'vouchers'] as $package) {
            self::assertNull(config($package.'.database.json_column_type'));
        }
        self::assertSame('signal_alert_deliveries', config('signals.database.tables.alert_deliveries'));
        self::assertSame('duniamedia-website', config('signals.integrations.browser.tracked_property.slug'));
        self::assertContains('subject_key', config('signals.features.privacy.property_allowlist'));
        self::assertIsArray(config('signals.ingestion.browser.event_allowlist'));
        self::assertSame('roles', config('authz.database.tables.roles'));
    }

    public function test_explicit_commerce_source_references_resolve_to_installed_packages(): void
    {
        $references = [];
        $loaders = ClassLoader::getRegisteredLoaders();

        foreach (['app', 'bootstrap', 'config', 'database', 'routes', 'resources/views', 'tests'] as $directory) {
            $root = base_path($directory);

            if (! is_dir($root)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                $path = $file->getPathname();

                if (! $file->isFile() || $file->getExtension() !== 'php' || str_starts_with($path, base_path('bootstrap/cache').DIRECTORY_SEPARATOR)) {
                    continue;
                }

                $tokens = token_get_all((string) file_get_contents($path));
                $tokens = array_values(array_filter($tokens, static fn ($token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));

                foreach ($tokens as $index => $token) {
                    if (! is_array($token) || ! in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                        continue;
                    }

                    $name = ltrim($token[1], '\\');

                    if (! str_starts_with($name, 'AIArmada\\')) {
                        continue;
                    }

                    $previous = $tokens[$index - 1] ?? null;
                    $next = $tokens[$index + 1] ?? null;
                    $isImport = is_array($previous) && $previous[0] === T_USE && ($next === ';' || (is_array($next) && $next[0] === T_AS));
                    $isStaticReference = is_array($next) && $next[0] === T_DOUBLE_COLON;

                    if ($isImport || $isStaticReference) {
                        $references[$name] = substr($path, strlen(base_path()) + 1).':'.$token[2];
                    }
                }
            }
        }

        $missing = [];

        foreach ($references as $name => $location) {
            $found = false;

            foreach ($loaders as $loader) {
                if ($loader->findFile($name) !== false) {
                    $found = true;
                    break;
                }
            }

            if (! $found) {
                $missing[] = $name.' at '.$location;
            }
        }

        self::assertNotEmpty($references);
        self::assertSame([], $missing);
    }
}
