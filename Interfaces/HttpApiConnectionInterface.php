<?php
namespace exface\UrlDataConnector\Interfaces;

/**
 * An HTTP connection that can describe its API with a metadata document.
 */
interface HttpApiConnectionInterface extends HttpConnectionInterface
{
    /**
     * Returns the URL of the API metadata document, such as an OpenAPI JSON file.
     */
    public function getMetadataUrl(): string;

    /**
     * Returns the name of the API type, such as OpenAPI or OData.
     */
    public function getType(): string;
}
