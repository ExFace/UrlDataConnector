<?php
namespace exface\UrlDataConnector\Tests\PHPUnit\Unit\AI;

use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\CommonLogic\DataSource;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Selectors\DataConnectorSelector;
use exface\Core\CommonLogic\Tasks\GenericTask;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\DataSources\DataConnectionNotFoundError;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\DataSources\ModelLoaderInterface;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\UrlDataConnector\AI\Tools\WebAPITool;
use exface\UrlDataConnector\AI\Tools\WebRequestTool;
use exface\UrlDataConnector\DataConnectors\HttpConnector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Checks optional HTTP tool availability with a real Workbench and model.
 *
 * @author GitHub Copilot
 */
final class WebRequestToolMissingConnectionTest extends TestCase
{
    /**
     * Both model loading and connection access failures remain tool-local warnings.
     *
     * @param class-string<WebRequestTool> $prototype
     * @param bool $failsDuringLoading
     * @return void
     */
    #[DataProvider('missingConnections')]
    public function testMissingConnectionDoesNotPreventToolPreparation(string $prototype, bool $failsDuringLoading): void
    {
        $workbench = new Workbench();
        $model = new Model($workbench);
        $source = new DataSource($model);
        $source->setName('Optional API');
        $loader = $this->createMock(ModelLoaderInterface::class);
        $loadSource = $loader->expects(self::once())->method('loadDataSource');
        if ($failsDuringLoading) {
            $loadSource->willThrowException(new DataConnectionNotFoundError('No connection for Optional API.'));
        } else {
            $loadSource->willReturn($source);
        }
        $model->setModelLoader($loader);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, $model);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('logException')
            ->with(self::isInstanceOf(\Throwable::class), LoggerInterface::WARNING);
        (new ReflectionProperty(Workbench::class, 'logger'))->setValue($workbench, $logger);

        $tool = new $prototype($workbench, new UxonObject([
            'name' => 'optional_api',
            'data_source' => 'example.Optional.Api',
            'description' => 'Read optional API data.',
        ]));
        self::assertTrue($tool->isDisabled());
        self::assertStringContainsString('Configure its data connection', $tool->getDisabledReason());
        $description = $tool->getDescription();
        self::assertSame('Read optional API data.', $description);
        self::assertStringContainsString('example.Optional.Api', $tool->getDisabledReason());
        self::assertNull($tool->getRules());
    }

    /**
     * Covers both tool prototypes and both missing-connection exception paths.
     *
     * @return array<string, array{class-string<WebRequestTool>, bool}>
     */
    public static function missingConnections(): array
    {
        return [
            'request loader failure' => [WebRequestTool::class, true],
            'api loader failure' => [WebAPITool::class, true],
            'request connection absent' => [WebRequestTool::class, false],
            'api connection absent' => [WebAPITool::class, false],
        ];
    }

    /**
     * A configured connection retains the normal description and metadata rules.
     *
     * @return void
     */
    public function testConfiguredApiStillAdvertisesMetadata(): void
    {
        $workbench = new Workbench();
        $model = new Model($workbench);
        $connection = new HttpConnector(new DataConnectorSelector($workbench, '\\' . HttpConnector::class));
        $connection->setUrl('https://api.example.test/');
        $connection->setSwaggerUrl('https://api.example.test/openapi.json');
        $source = new DataSource($model);
        $source->setConnection($connection);
        $loader = $this->createMock(ModelLoaderInterface::class);
        $loader->expects(self::once())->method('loadDataSource')->willReturn($source);
        $model->setModelLoader($loader);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, $model);
        $tool = new WebAPITool($workbench, new UxonObject([
            'data_source' => 'example.Optional.Api',
            'description' => 'Read optional API data.',
        ]));

        self::assertFalse($tool->isDisabled());
        self::assertNull($tool->getDisabledReason());
        self::assertSame('Read optional API data.', $tool->getDescription());
        self::assertStringContainsString('https://api.example.test/openapi.json', $tool->getRules());
    }

    /**
     * Other initialization failures disable only the tool without exposing error details.
     *
     * @param class-string<WebRequestTool> $prototype
     * @param \Throwable $error
     * @return void
     */
    #[DataProvider('toolPreparationPaths')]
    public function testInitializationFailureDisablesTool(string $prototype, \Throwable $error): void
    {
        $workbench = new Workbench();
        $model = new Model($workbench);
        $loader = $this->createMock(ModelLoaderInterface::class);
        $loader->expects(self::once())->method('loadDataSource')->willThrowException($error);
        $model->setModelLoader($loader);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, $model);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('logException')->with(self::identicalTo($error), LoggerInterface::WARNING);
        (new ReflectionProperty(Workbench::class, 'logger'))->setValue($workbench, $logger);
        $tool = new $prototype($workbench, new UxonObject([
            'data_source' => 'example.Optional.Api',
            'description' => 'Read optional API data.',
        ]));

        self::assertSame('Read optional API data.', $tool->getDescription());
        self::assertTrue($tool->isDisabled());
        $reason = $tool->getDisabledReason();
        self::assertStringContainsString('connection could not be initialized', $reason);
        self::assertStringContainsString('workbench logs', $reason);
        self::assertStringNotContainsString($error->getMessage(), $reason);
        self::assertStringNotContainsString('does not have a connection', $reason);
        self::assertNull($tool->getRules());
    }

    /**
     * Covers ordinary request rules and specialized API metadata rules.
     *
     * @return array<string, array{class-string<WebRequestTool>, \Throwable}>
     */
    public static function toolPreparationPaths(): array
    {
        return [
            'request exception' => [WebRequestTool::class, new RuntimeException('Model storage unavailable.')],
            'api exception' => [WebAPITool::class, new RuntimeException('Model storage unavailable.')],
            'request PHP error' => [WebRequestTool::class, new \TypeError('Invalid connector configuration.')],
            'api PHP error' => [WebAPITool::class, new \TypeError('Invalid connector configuration.')],
        ];
    }

    /**
     * An explicit disabled state skips initialization until the tool is enabled again.
     *
     * @return void
     */
    public function testExplicitDisablingSkipsConnectionChecks(): void
    {
        $workbench = new Workbench();
        $model = new Model($workbench);
        $source = new DataSource($model);
        $connection = new HttpConnector(new DataConnectorSelector($workbench, '\\' . HttpConnector::class));
        $source->setConnection($connection);
        $loader = $this->createMock(ModelLoaderInterface::class);
        $loader->expects(self::once())->method('loadDataSource')->willReturn($source);
        $model->setModelLoader($loader);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, $model);
        $tool = new WebRequestTool($workbench, new UxonObject([
            'data_source' => 'example.Optional.Api',
            'description' => 'Read optional API data.',
        ]));
        $tool->setDisabled(true, 'enable the optional integration.');

        self::assertTrue($tool->isDisabled());
        self::assertSame('Read optional API data.', $tool->getDescription());
        self::assertSame('enable the optional integration.', $tool->getDisabledReason());
        self::assertNull($tool->getRules());

        $tool->setDisabled(false, '');

        self::assertFalse($tool->isDisabled());
        self::assertSame('Read optional API data.', $tool->getDescription());
        self::assertNull($tool->getDisabledReason());
    }

    /**
     * Clearing a failed state retries initialization instead of retaining a stale warning.
     *
     * @return void
     */
    public function testReenablingRetriesFailedInitialization(): void
    {
        $workbench = new Workbench();
        $model = new Model($workbench);
        $source = new DataSource($model);
        $source->setConnection(new HttpConnector(new DataConnectorSelector($workbench, '\\' . HttpConnector::class)));
        $attempt = 0;
        $loader = $this->createMock(ModelLoaderInterface::class);
        $loader->expects(self::exactly(2))->method('loadDataSource')->willReturnCallback(
            static function () use (&$attempt, $source): DataSource {
                if ($attempt++ === 0) {
                    throw new DataConnectionNotFoundError('Connection not yet configured.');
                }
                return $source;
            }
        );
        $model->setModelLoader($loader);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, $model);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('logException');
        (new ReflectionProperty(Workbench::class, 'logger'))->setValue($workbench, $logger);
        $tool = new WebRequestTool($workbench, new UxonObject([
            'data_source' => 'example.Optional.Api',
            'description' => 'Read optional API data.',
        ]));

        self::assertTrue($tool->isDisabled());
        self::assertTrue($tool->isDisabled());
        $tool->setDisabled(false, '');

        self::assertFalse($tool->isDisabled());
        self::assertNull($tool->getDisabledReason());
        self::assertSame('Read optional API data.', $tool->getDescription());
    }

    /**
     * Availability checks validate connections without generating API rules.
     *
     * @return void
     */
    public function testAvailabilityDoesNotGenerateRules(): void
    {
        $workbench = new Workbench();
        $model = new Model($workbench);
        $connection = new HttpConnector(new DataConnectorSelector($workbench, '\\' . HttpConnector::class));
        $connection->setUrl('https://api.example.test/');
        $connection->setSwaggerUrl('https://api.example.test/openapi.json');
        $source = new DataSource($model);
        $source->setConnection($connection);
        $loader = $this->createMock(ModelLoaderInterface::class);
        $loader->expects(self::once())->method('loadDataSource')->willReturn($source);
        $model->setModelLoader($loader);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, $model);
        $tool = $this->getMockBuilder(WebAPITool::class)
            ->setConstructorArgs([$workbench, new UxonObject(['data_source' => 'example.Optional.Api'])])
            ->onlyMethods(['getRules'])
            ->getMock();
        $tool->expects(self::never())->method('getRules');

        self::assertFalse($tool->isDisabled());
        self::assertFalse($tool->isDisabled());
    }

    /**
     * Direct calls reject disabled tools with their reason without opening a connection.
     *
     * @param class-string<WebRequestTool> $prototype
     * @param string $path
     * @return void
     */
    #[DataProvider('disabledCalls')]
    public function testDisabledInvocationReportsReasonWithoutOpeningConnection(string $prototype, string $path): void
    {
        $workbench = new Workbench();
        $model = new Model($workbench);
        $loader = $this->createMock(ModelLoaderInterface::class);
        $loader->expects(self::never())->method('loadDataSource');
        $model->setModelLoader($loader);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, $model);
        $tool = new $prototype($workbench, new UxonObject([
            'data_source' => 'example.Optional.Api',
            'request_methods_allowed' => ['GET'],
            'request_paths_allowed' => ['products'],
        ]));
        $tool->setDisabled(true, 'configure the optional integration.');

        $this->expectException(AiToolRuntimeError::class);
        $this->expectExceptionMessage('This tool is disabled because configure the optional integration.');
        $tool->invoke($this->createStub(AiTaskHandlerInterface::class), new GenericTask($workbench), ['GET', $path]);
    }

    /**
     * Covers base-relative requests and the API's metadata request path.
     *
     * @return array<string, array{class-string<WebRequestTool>, string}>
     */
    public static function disabledCalls(): array
    {
        return [
            'HTTP request' => [WebRequestTool::class, 'products'],
            'API request' => [WebAPITool::class, 'products'],
            'API metadata' => [WebAPITool::class, 'https://api.example.test/openapi.json'],
        ];
    }

    /**
     * A first-call initialization failure becomes a disabled-tool error, not a PHP error.
     *
     * @param class-string<WebRequestTool> $prototype
     * @param string $path
     * @return void
     */
    #[DataProvider('disabledCalls')]
    public function testInvocationInitializationFailureReportsDisabledReason(string $prototype, string $path): void
    {
        $workbench = new Workbench();
        $model = new Model($workbench);
        $loader = $this->createMock(ModelLoaderInterface::class);
        $error = new \TypeError('Invalid connector configuration.');
        $loader->expects(self::once())->method('loadDataSource')->willThrowException($error);
        $model->setModelLoader($loader);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, $model);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('logException')->with($error, LoggerInterface::WARNING);
        (new ReflectionProperty(Workbench::class, 'logger'))->setValue($workbench, $logger);
        $tool = new $prototype($workbench, new UxonObject([
            'data_source' => 'example.Optional.Api',
            'request_methods_allowed' => ['GET'],
            'request_paths_allowed' => ['products'],
        ]));

        $this->expectException(AiToolRuntimeError::class);
        $this->expectExceptionMessage('This tool is disabled because its data source connection could not be initialized.');
        $tool->invoke($this->createStub(AiTaskHandlerInterface::class), new GenericTask($workbench), ['GET', $path]);
    }
}
