<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use Ladybug\Config;
use Ladybug\Connector\ConnectorFactory;
use Ladybug\Connector\Ext\ExtConnector;
use Ladybug\Connector\Ffi\FfiConnector;
use Ladybug\Connector\Ffi\LibraryLocator;
use Ladybug\Database;
use Ladybug\Exception\ConnectorException;
use Ladybug\Exception\IncompatibleLibraryException;
use Ladybug\Exception\InvalidArgumentException;
use Ladybug\Tests\Fake\FakeConnector;
use Ladybug\Tests\Fake\IncompatibleConnector;
use Ladybug\Tests\Fake\ProbeSpyConnector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConnectorFactory::class)]
final class ConnectorFactoryTest extends TestCase
{
    protected function setUp(): void
    {
        ConnectorFactory::reset();
        FakeConnector::reset();
    }

    protected function tearDown(): void
    {
        ConnectorFactory::reset();
        FakeConnector::reset();
        putenv('LADYBUG_CONNECTOR');
        putenv('LADYBUG_LIBRARY');
    }

    public function testDescribesEveryBuiltInBackend(): void
    {
        $diagnostics = ConnectorFactory::diagnostics();

        self::assertArrayHasKey('ext', $diagnostics);
        self::assertArrayHasKey('ffi', $diagnostics);
        self::assertSame(ExtConnector::priority(), $diagnostics['ext']['priority']);
        self::assertSame(FfiConnector::priority(), $diagnostics['ffi']['priority']);
        foreach ($diagnostics as $info) {
            self::assertNotSame('', $info['detail'], 'every backend explains its state');
        }
    }

    public function testRanksTheNativeExtensionAboveFfi(): void
    {
        self::assertGreaterThan(
            FfiConnector::priority(),
            ExtConnector::priority(),
            'the native extension must win when both are available',
        );
    }

    public function testPicksTheHighestPriorityAvailableBackend(): void
    {
        FakeConnector::$priorityValue = 9000;
        ConnectorFactory::register('fake', FakeConnector::class);

        self::assertSame('fake', ConnectorFactory::availableIds()[0]);
        self::assertSame('fake', ConnectorFactory::create()->id());
    }

    public function testSkipsUnavailableBackends(): void
    {
        FakeConnector::$available = false;
        ConnectorFactory::register('fake', FakeConnector::class);

        self::assertNotContains('fake', ConnectorFactory::availableIds());
    }

    public function testHonoursAnExplicitChoiceFromConfig(): void
    {
        FakeConnector::$priorityValue = 1; // lowest, so only an explicit request selects it
        ConnectorFactory::register('fake', FakeConnector::class);

        self::assertSame('fake', ConnectorFactory::create(new Config(connector: 'fake'))->id());
    }

    public function testHonoursTheEnvironmentOverride(): void
    {
        FakeConnector::$priorityValue = 1;
        ConnectorFactory::register('fake', FakeConnector::class);
        putenv('LADYBUG_CONNECTOR=fake');

        self::assertSame('fake', ConnectorFactory::create()->id());
    }

    public function testConfigBeatsTheEnvironmentOverride(): void
    {
        ConnectorFactory::register('fake', FakeConnector::class);
        putenv('LADYBUG_CONNECTOR=ffi');

        self::assertSame('fake', ConnectorFactory::create(new Config(connector: 'fake'))->id());
    }

    public function testRejectsAnUnknownConnectorName(): void
    {
        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessageMatches('/Unknown connector "redis".*Registered: ext, ffi/s');

        ConnectorFactory::create(new Config(connector: 'redis'));
    }

    public function testExplainsWhyAnExplicitlyRequestedBackendIsUnusable(): void
    {
        FakeConnector::$available = false;
        ConnectorFactory::register('fake', FakeConnector::class);

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessageMatches('/requested explicitly but is not usable/');

        ConnectorFactory::create(new Config(connector: 'fake'));
    }

    public function testAMistypedLibraryPathIsReportedRatherThanReplaced(): void
    {
        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessageMatches('~/definitely/not/here/liblbug\.so~');

        ConnectorFactory::create(new Config(connector: 'ffi', libraryPath: '/definitely/not/here/liblbug.so'));
    }

    public function testALibraryPathWorksWhenTheDefaultSearchFindsNothing(): void
    {
        $library = LibraryLocator::find();
        if ($library === null || !FfiConnector::ffiIsUsable()) {
            self::markTestSkipped('needs ext-ffi and liblbug');
        }

        putenv('LADYBUG_LIBRARY=/definitely/not/here/liblbug.so');

        self::assertSame(
            'ffi',
            ConnectorFactory::create(new Config(connector: 'ffi', libraryPath: $library))->id(),
        );
    }

    public function testALibraryPathSelectsFfiEvenWithTheExtensionLoaded(): void
    {
        FakeConnector::$priorityValue = 9000;
        ConnectorFactory::register('fake', FakeConnector::class);

        $library = LibraryLocator::find();
        if ($library === null || !FfiConnector::ffiIsUsable()) {
            self::markTestSkipped('needs ext-ffi and liblbug');
        }

        putenv('LADYBUG_LIBRARY=/definitely/not/here/liblbug.so');

        self::assertSame('ffi', ConnectorFactory::create(new Config(libraryPath: $library))->id());
    }

    public function testAWrongLibraryPathDoesNotFallBackAndIsNotShownAsReady(): void
    {
        ConnectorFactory::register('fake', FakeConnector::class);
        $path = '/definitely/not/here/liblbug.so';

        try {
            ConnectorFactory::create(new Config(libraryPath: $path));
            self::fail('a wrong libraryPath must not be replaced');
        } catch (ConnectorException $e) {
            self::assertStringStartsWith('Config::$libraryPath selects connector "ffi"', $e->getMessage());
            self::assertStringContainsString($path, $e->getMessage());
            self::assertMatchesRegularExpression('~ext\s+\[skip\] — not used: libraryPath is set~', $e->getMessage());
            self::assertMatchesRegularExpression('~ffi\s+\[skip\] — ~', $e->getMessage());
            self::assertStringNotContainsString('[ok]', $e->getMessage());
        }
    }

    public function testAFileThatCannotBeLoadedIsShownAsSkippedWithItsError(): void
    {
        if (!FfiConnector::ffiIsUsable()) {
            self::markTestSkipped('needs ext-ffi');
        }

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessageMatches('~ffi\s+\[skip\] — Failed to load liblbug from ~');

        ConnectorFactory::create(new Config(libraryPath: __FILE__));
    }

    public function testAutomaticSelectionShowsAFailedCandidateAsSkipped(): void
    {
        if (\extension_loaded(ExtConnector::EXTENSION) || !FfiConnector::ffiIsUsable()) {
            self::markTestSkipped('needs ext-ffi and no ext-ladybug');
        }

        putenv('LADYBUG_LIBRARY=' . __FILE__);

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessageMatches('~ffi\s+\[skip\] — Failed to load liblbug from ~');

        ConnectorFactory::create();
    }

    public function testRefusesTheExtensionRequestedByConfigTogetherWithALibraryPath(): void
    {
        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessageMatches('/"ext" was requested, but Config::\$libraryPath is set/');

        ConnectorFactory::create(new Config(connector: 'ext', libraryPath: '/some/liblbug.so'));
    }

    public function testRefusesTheExtensionRequestedByTheEnvironmentTogetherWithALibraryPath(): void
    {
        putenv('LADYBUG_CONNECTOR=ext');

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessageMatches('/"ext" was requested, but Config::\$libraryPath is set/');

        ConnectorFactory::create(new Config(libraryPath: '/some/liblbug.so'));
    }

    public function testDiagnosticsDoNotShowFfiAsReadyWhenTheExtensionIsRequestedWithALibraryPath(): void
    {
        $diagnostics = ConnectorFactory::diagnostics(new Config(connector: 'ext', libraryPath: __FILE__));

        self::assertFalse($diagnostics['ffi']['available']);
        self::assertStringContainsString('which is an error', $diagnostics['ffi']['detail']);
    }

    public function testAFailureStatesItsReasonOnce(): void
    {
        try {
            ConnectorFactory::create(new Config(libraryPath: '/definitely/not/here/liblbug.so'));
            self::fail('a wrong libraryPath must fail');
        } catch (ConnectorException $e) {
            $reason = $e->getPrevious()?->getMessage();
            self::assertNotNull($reason);
            self::assertSame(1, substr_count($e->getMessage(), $reason));
        }
    }

    public function testAnEmptyLibraryPathMeansUnset(): void
    {
        FakeConnector::$priorityValue = 9000;
        ConnectorFactory::register('fake', FakeConnector::class);
        $config = new Config(libraryPath: '');

        self::assertSame('fake', ConnectorFactory::create($config)->id());
        self::assertSame(ConnectorFactory::diagnostics(), ConnectorFactory::diagnostics($config));
    }

    public function testTheLibraryVariableDoesNotChangeTheSelection(): void
    {
        FakeConnector::$priorityValue = 9000;
        ConnectorFactory::register('fake', FakeConnector::class);
        putenv('LADYBUG_LIBRARY=/definitely/not/here/liblbug.so');

        self::assertSame('fake', ConnectorFactory::create()->id());
    }

    public function testDiagnosticsWithALibraryPathDescribeThatPath(): void
    {
        $missing = ConnectorFactory::diagnostics(new Config(libraryPath: '/definitely/not/here/liblbug.so'));

        self::assertSame('not used: libraryPath is set', $missing['ext']['detail']);
        self::assertFalse($missing['ext']['available']);
        self::assertFalse($missing['ffi']['available']);
        self::assertStringContainsString('/definitely/not/here/liblbug.so', $missing['ffi']['detail']);

        $found = ConnectorFactory::diagnostics(new Config(libraryPath: __FILE__));

        self::assertSame(FfiConnector::ffiIsUsable(), $found['ffi']['available']);
        self::assertStringContainsString(__FILE__, $found['ffi']['detail']);
    }

    public function testDoesNotProbeBackendsBelowTheWinner(): void
    {
        ProbeSpyConnector::$probes = 0;
        FakeConnector::$priorityValue = 9000;
        ConnectorFactory::register('spy', ProbeSpyConnector::class);
        ConnectorFactory::register('fake', FakeConnector::class);

        ConnectorFactory::create();

        self::assertSame(0, ProbeSpyConnector::$probes);
    }

    public function testRejectsARegistrationThatIsNotAConnector(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/does not implement/');

        /** @phpstan-ignore argument.type (deliberately wrong, that is the point) */
        ConnectorFactory::register('bogus', \stdClass::class);
    }

    public function testReusesOneInstancePerBackend(): void
    {
        ConnectorFactory::register('fake', FakeConnector::class);

        $first = ConnectorFactory::create(new Config(connector: 'fake'));
        $second = ConnectorFactory::create(new Config(connector: 'fake'));

        self::assertSame($first, $second, 'liblbug should be dlopened once per process');
        self::assertSame(1, FakeConnector::$constructed);
    }

    public function testAnExplicitChoiceKeepsTheIncompatibleLibraryClass(): void
    {
        ConnectorFactory::register('fake', IncompatibleConnector::class);

        try {
            Database::inMemory(new Config(connector: 'fake'));
            self::fail('an unsupported liblbug must fail');
        } catch (IncompatibleLibraryException $e) {
            self::assertStringStartsWith('Connector "fake" was requested explicitly but is not usable', $e->getMessage());
            self::assertStringContainsString(IncompatibleConnector::MESSAGE, $e->getMessage());
            self::assertInstanceOf(IncompatibleLibraryException::class, $e->getPrevious());
        }
    }

    public function testAutomaticSelectionKeepsTheIncompatibleLibraryWhenNothingWorks(): void
    {
        ConnectorFactory::register('ext', IncompatibleConnector::class);
        ConnectorFactory::register('ffi', IncompatibleConnector::class);

        try {
            ConnectorFactory::create();
            self::fail('no connector works');
        } catch (IncompatibleLibraryException $e) {
            self::assertStringStartsWith('No LadybugDB connector is available.', $e->getMessage());
            self::assertStringContainsString(IncompatibleConnector::MESSAGE, $e->getMessage());
            self::assertInstanceOf(IncompatibleLibraryException::class, $e->getPrevious());
        }
    }

    public function testAutomaticSelectionFallsBackFromAnIncompatibleLibrary(): void
    {
        FakeConnector::$priorityValue = 8000;
        ConnectorFactory::register('incompatible', IncompatibleConnector::class);
        ConnectorFactory::register('fake', FakeConnector::class);

        self::assertSame('fake', ConnectorFactory::create()->id());
    }

    public function testResetForgetsCustomRegistrations(): void
    {
        ConnectorFactory::register('fake', FakeConnector::class);
        ConnectorFactory::reset();

        $this->expectException(ConnectorException::class);
        ConnectorFactory::create(new Config(connector: 'fake'));
    }
}
