<?php
namespace exface\UrlDataConnector\Tests\PHPUnit\Unit\AI;

use axenox\GenAI\Common\Mcp\AiToolMcpAdapter;
use exface\Core\CommonLogic\DataSource;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Selectors\DataConnectorSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Interfaces\DataSources\ModelLoaderInterface;
use exface\UrlDataConnector\AI\Tools\WebAPITool;
use exface\UrlDataConnector\DataConnectors\HttpConnector;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Guards MCP startup against failures while advertising API metadata rules.
 */
final class WebApiMcpDefinitionTest extends TestCase
{
    /**
     * Builds a complete MCP definition with the configured metadata URL and path prefix.
     *
     * @return void
     */
    public function testConfiguredApiBuildsMcpDefinition(): void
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
            'name' => 'ExampleApi',
            'description' => 'Read example API data.',
            'data_source' => 'example.Shop.Api',
            'request_base_path' => 'catalog',
        ]));

        $definition = (new AiToolMcpAdapter($tool))->createDefinition();

        self::assertStringContainsString('{"method":"GET","path":"https://api.example.test/openapi.json"}', $definition->description);
        self::assertStringContainsString('OpenAPI metadata', $definition->description);
        self::assertStringContainsString('Include the configured prefix `catalog/` exactly once', $definition->description);
        self::assertSame(['method', 'path'], $definition->inputSchema['required']);
    }

    /**
     * Direct rule reads and MCP advertisement respect an explicitly disabled API tool.
     *
     * @return void
     */
    public function testDisabledApiDoesNotReadMetadata(): void
    {
        $tool = new WebAPITool(new Workbench(), new UxonObject([
            'name' => 'ExampleApi',
            'description' => 'Read example API data.',
        ]));
        $tool->setDisabled(true, 'configure the optional API.');

        self::assertNull($tool->getRules());
        $definition = (new AiToolMcpAdapter($tool))->createDefinition();
        self::assertStringContainsString('WARNING: this tool is disabled because configure the optional API.', $definition->description);
        self::assertStringNotContainsString('fetch the OpenAPI metadata', $definition->description);
    }
}
