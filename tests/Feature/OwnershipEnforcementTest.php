<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class OwnershipEnforcementTest extends TestCase
{
    public function test_owned_write_rule_fails_for_a_writer_outside_the_owning_feature(): void
    {
        $this->assertSame(1, $this->analyse($this->writeProbe(
            'ForeignWriterProbe',
            'App\\Features\\Sales\\EntryPoints\\Http',
            <<<'PHP'
                public function write(): void
                {
                    \App\Features\Catalog\Models\MediaProperty::query()->create(['name' => 'x', 'slug' => 'x', 'property_type' => 'channel']);
                }
                PHP,
        )));
    }

    public function test_owned_write_rule_passes_for_a_declared_persistence_writer(): void
    {
        $process = new Process([
            base_path('vendor/bin/phpstan'),
            'analyse',
            '-c',
            base_path('tools/architecture-phpstan.neon'),
            '--autoload-file='.base_path('tools/Architecture/autoload.php'),
            '--no-progress',
            app_path('Features/Catalog/Persistence/WriteMediaProperties.php'),
        ], base_path());

        $process->setTimeout(180);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
    }

    public function test_cached_ownership_results_follow_model_source_and_catalog_changes(): void
    {
        $root = sys_get_temp_dir().'/duniamedia-ownership-'.bin2hex(random_bytes(8));
        $feature = $root.'/app/Features/CacheProbe';
        File::ensureDirectoryExists($feature.'/Actions');
        File::ensureDirectoryExists($feature.'/Models');

        try {
            $writer = 'App\\Features\\CacheProbe\\Actions\\Write';
            $manifest = $feature.'/feature.json';
            File::put($manifest, json_encode([
                'schema' => 1,
                'name' => 'CacheProbe',
                'owns' => ['table:cache_probe' => [$writer]],
            ], JSON_THROW_ON_ERROR));
            File::put($feature.'/FeatureServiceProvider.php', '<?php namespace App\Features\CacheProbe; final class FeatureServiceProvider {}');
            File::put($feature.'/Actions/Write.php', '<?php namespace App\Features\CacheProbe\Actions; use App\Features\CacheProbe\Models\Probe; final class Write { public function run(): void { (new Probe)->save(); } }');
            $model = $feature.'/Models/Probe.php';
            $original = '<?php namespace App\Features\CacheProbe\Models; final class Probe extends \Illuminate\Database\Eloquent\Model { protected $table = "cache_probe"; }';
            File::put($model, $original);
            $config = $root.'/phpstan.neon';
            $autoload = base_path('vendor/autoload.php');
            File::put($config, <<<NEON
                parameters:
                    customRulesetUsed: true
                    paths:
                        - app
                    tmpDir: cache
                    bootstrapFiles:
                        - {$autoload}
                services:
                    -
                        class: AppArchitecture\StaticAnalysis\OwnedWriteRule
                        arguments:
                            projectRoot: %currentWorkingDirectory%
                        tags:
                            - phpstan.rules.rule
                    -
                        class: AppArchitecture\StaticAnalysis\OwnedWriteCacheMeta
                        arguments:
                            projectRoot: %currentWorkingDirectory%
                        tags:
                            - phpstan.resultCacheMetaExtension
                NEON);

            $run = static function () use ($root, $config): Process {
                $process = new Process([
                    base_path('vendor/bin/phpstan'),
                    'analyse',
                    '-c',
                    $config,
                    '--autoload-file='.base_path('tools/Architecture/autoload.php'),
                    '--error-format=json',
                    '--no-progress',
                    '-vv',
                ], $root);
                $process->setTimeout(180);
                $process->run();

                return $process;
            };

            $cold = $run();
            $this->assertSame(0, $cold->getExitCode(), $cold->getErrorOutput().$cold->getOutput());
            $warm = $run();
            $this->assertSame($cold->getOutput(), $warm->getOutput());
            $this->assertStringContainsString('0 files will be reanalysed', $warm->getErrorOutput());

            File::put($model, str_replace('"cache_probe"', '"unclaimed"', $original));
            $changed = $run();
            $this->assertSame(1, $changed->getExitCode());
            $this->assertStringContainsString('architecture.writeOwner', $changed->getOutput());
            $this->assertStringContainsString('Result cache restored', $changed->getErrorOutput());

            File::delete($root.'/cache/resultCache.php');
            $fresh = $run();
            $this->assertSame($changed->getOutput(), $fresh->getOutput());

            File::put($model, $original);
            $this->assertSame(0, $run()->getExitCode());
            File::put($manifest, '{"schema":1,"name":"CacheProbe","owns":{}}');
            $ownerChanged = $run();
            $this->assertSame(1, $ownerChanged->getExitCode());
            $this->assertStringContainsString('architecture.writeOwner', $ownerChanged->getOutput());
        } finally {
            File::deleteDirectory($root);
        }
    }

    private function writeProbe(string $class, string $namespace, string $body): string
    {
        $directory = app_path(str_replace('\\', '/', mb_substr($namespace, 4)));
        File::ensureDirectoryExists($directory);

        $path = $directory.'/'.$class.'.php';

        File::put($path, <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$namespace};

            final readonly class {$class}
            {
            {$body}
            }
            PHP);

        return $path;
    }

    private function analyse(string $path): int
    {
        $process = new Process([
            base_path('vendor/bin/phpstan'),
            'analyse',
            '-c',
            base_path('tools/architecture-phpstan.neon'),
            '--autoload-file='.base_path('tools/Architecture/autoload.php'),
            '--no-progress',
            '--error-format=json',
            $path,
        ], base_path());

        $process->setTimeout(180);

        try {
            $process->run();
            $this->assertStringContainsString('architecture.foreignWrite', $process->getOutput().$process->getErrorOutput());

            return $process->getExitCode() ?? 1;
        } finally {
            File::delete($path);
        }
    }
}
