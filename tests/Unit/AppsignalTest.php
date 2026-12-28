<?php

namespace Appsignal\Tests\Unit;

use Appsignal\Appsignal;
use Appsignal\Config;
use Appsignal\Environments\Environment;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class AppsignalTest extends TestCase
{
    use CapturesWarnings;

    protected function setUp(): void
    {
        $_ENV['_APPSIGNAL_TEST'] = true;
    }

    protected function tearDown(): void
    {
        Appsignal::setInstance(null);
        $this->cleanupFixtures();
        unset($_ENV['_APPSIGNAL_TEST']);
    }

    public function testClassIsSingleton(): void
    {
        $first = Appsignal::getInstance();
        $second = Appsignal::getInstance();

        $this->assertSame($first, $second);
    }

    public function testSetInstanceReplacesInstance(): void
    {
        $original = Appsignal::getInstance();

        Appsignal::setInstance(null);

        $new = Appsignal::getInstance();

        $this->assertNotSame($original, $new);
    }

    public function testBasePathGetterAndSetter(): void
    {
        $appSignal = Appsignal::getInstance();

        // default should be null
        $this->assertNull($appSignal->getBasePath());

        $appSignal->setBasePath('/some/path');

        $this->assertEquals('/some/path', $appSignal->getBasePath());

        // can reset by setting to null
        $appSignal->setBasePath(null);

        $this->assertNull($appSignal->getBasePath());
    }

    public function testExtensionIsLoaded(): void
    {
        $result = Appsignal::extensionIsLoaded();

        $this->assertSame(extension_loaded('opentelemetry'), $result);
    }

    #[Group('no-extension')]
    public function testDoesNotInitializeWithoutExtension(): void
    {
        $dir = $this->createTempDir();
        file_put_contents($dir . '/.env', $this->validEnv());

        $appsignal = Appsignal::getInstance();
        $appsignal->setBasePath($dir);
        $appsignal->setFramework('vanilla');

        $this->assertFalse(Appsignal::extensionIsLoaded());

        $warning = $this->callAndCaptureWarnings(function () use ($appsignal) {
            $appsignal->initialize();
        });

        $this->assertEquals('Appsignal: the "opentelemetry" PHP extension is not loaded. Appsignal will not be initialized.', $warning);

        $this->assertFalse($appsignal->isInitialized());
    }

    #[RunInSeparateProcess]
    public function testInitializesWithExtension(): void
    {
        $dir = $this->createTempDir();
        file_put_contents($dir . '/.env', $this->validEnv());

        $appsignal = Appsignal::getInstance();
        $appsignal->setBasePath($dir);
        $appsignal->setFramework('vanilla');

        $this->assertTrue(Appsignal::extensionIsLoaded());

        $warning = $this->callAndCaptureWarnings(function () use ($appsignal) {
            $appsignal->initialize();
        });

        $this->assertEquals("", $warning);
        $this->assertTrue($appsignal->isInitialized());
    }

    #[RunInSeparateProcess]
    public function testDoesNotInitializeIfNotActive(): void
    {
        $dir = $this->createTempDir();
        file_put_contents($dir . '/.env', $this->validEnv(active: false));

        $appsignal = Appsignal::getInstance();
        $appsignal->setBasePath($dir);
        $appsignal->setFramework('vanilla');

        $this->assertTrue(Appsignal::extensionIsLoaded());

        $warning = $this->callAndCaptureWarnings(function () use ($appsignal) {
            $appsignal->initialize();
        });

        $this->assertEquals("", $warning);
        $this->assertFalse($appsignal->isInitialized());
    }

    #[RunInSeparateProcess]
    public function testGetRevisionFromGitReturnsCommitHash(): void
    {
        $dir = $this->createTempDir();
        exec("git -C " . escapeshellarg($dir) . " init 2>/dev/null");
        exec("git -C " . escapeshellarg($dir) . " -c user.name=Test -c user.email=test@test.com -c commit.gpgsign=false commit --allow-empty -m 'init' 2>/dev/null");

        $appSignal = Appsignal::getInstance();
        $appSignal->setBasePath($dir);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $appSignal->getRevision());
    }

    public function testGetRevisionReturnsUnknownWhenBasePathIsNull(): void
    {
        $appSignal = Appsignal::getInstance();
        $appSignal->setBasePath(null);

        $this->assertEquals('unknown', $appSignal->getRevision());
    }

    public function testGetRevisionReturnsUnknownForNonGitDirectory(): void
    {
        $fixtureDir = $this->createTempDir();

        $appSignal = Appsignal::getInstance();
        $appSignal->setBasePath($fixtureDir);

        $this->assertEquals('unknown', $appSignal->getRevision());
    }

    #[Group('no-extension')]
    public function testInitializeWarnsWhenExtensionIsNotLoaded(): void
    {
        $appSignal = Appsignal::getInstance();

        $warning = $this->callAndCaptureWarnings(fn() => $appSignal->initialize());

        $this->assertStringContainsString('opentelemetry', $warning);
        $this->assertStringContainsString('not loaded', $warning);
    }

    public function testInitializeWarnsWhenConfigIsInvalid(): void
    {
        $invalidConfig = new Config(name: 'Test App');

        $environment = new class ($invalidConfig) implements Environment {
            public function __construct(private Config $config) {}
            public function registerInstrumentation(): void {}
            public function applyPatches(): void {}
            public function getConfig(): Config
            {
                return $this->config;
            }
        };

        $appSignal = new class ($environment) extends Appsignal {
            public function __construct(private Environment $testEnv) {}

            protected function detectEnvironment(): Environment
            {
                return $this->testEnv;
            }
        };

        Appsignal::setInstance($appSignal);

        $warning = $this->callAndCaptureWarnings(fn() => $appSignal->initialize());

        $this->assertStringContainsString('configuration is invalid', $warning);
        $this->assertStringContainsString('push_api_key', $warning);
        $this->assertStringContainsString('collector_endpoint', $warning);
        $this->assertStringContainsString('environment', $warning);
        $this->assertStringNotContainsString("'name'", $warning);
    }

    public function testResourceReportsLanguageIntegrationVersion(): void
    {
        $resource = Appsignal::getInstance()->buildResource(new Config());

        $this->assertSame(
            'php-' . Appsignal::VERSION,
            $resource->getAttributes()->get('appsignal.config.language_integration')
        );
    }

    public function testResourceDoesNotAskGitWhenRevisionIsConfigured(): void
    {
        $appSignal = new class extends Appsignal {
            public int $gitCalls = 0;

            public function __construct() {}

            protected function getRevisionFromGit(): string
            {
                $this->gitCalls++;

                return 'from-git';
            }
        };

        $revision = $appSignal->buildResource(new Config(revision: 'abc123'))
            ->getAttributes()->get('appsignal.config.revision');

        $this->assertSame('abc123', $revision);
        $this->assertSame(0, $appSignal->gitCalls);

        $revision = $appSignal->buildResource(new Config())
            ->getAttributes()->get('appsignal.config.revision');

        $this->assertSame('from-git', $revision);
        $this->assertSame(1, $appSignal->gitCalls);
    }

    /** @var string[] */
    protected array $fixtures = [];

    protected function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/appsignal_test_' . uniqid();
        mkdir($dir);
        $this->fixtures[] = $dir;

        return $dir;
    }

    protected function cleanupFixtures(): void
    {
        foreach ($this->fixtures as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }

            rmdir($dir);
        }

        $this->fixtures = [];
    }

    protected function validEnv(bool $active = true): string
    {
        $isActive = $active ? 'true' : 'false';

        return "APPSIGNAL_PUSH_API_KEY=test_key\nAPPSIGNAL_COLLECTOR_ENDPOINT=http://localhost:8099\nAPPSIGNAL_APP_NAME=Foo\nAPPSIGNAL_APP_ENV=production\nAPPSIGNAL_ACTIVE=$isActive";
    }
}
