# Calling web APIs from an AI agent

Set `data_source` in the `WebAPITool` configuration to an HTTP data source alias. For OpenAPI,
set `swagger_url` on the connection to the OpenAPI JSON document. OData
connections use the service's `$metadata` endpoint unless `metadata_url` is
set. The document may be outside the API base path, but its URL must use the
same scheme (HTTP or HTTPS), host, and port as the API base URL. The URL is
visible to the model, so keep credentials on the connection.

If the referenced data source has no connection, `WebRequestTool` and `WebAPITool`
start their tool description with `WARNING: this tool is disabled because data source  "<alias>" does not have a connection`.
The regular description and any available rules remain, so the agent can explain
why it cannot use the tool. Connection-dependent API metadata rules are unavailable
until a connection is configured.

The tool tells the model to fetch the exact metadata URL first, then use the
document to make base-relative requests with the same tool. Optionally set
`"request_base_path": "tickets/2"` to tell the model to use `tickets/2/list`
for a `/list` operation. The tool does not infer or prepend this prefix. Put
query parameters in `query`, not in `path`. The metadata
request is a fixed `GET` with no redirects. The workbench caches the metadata
for 30 minutes per user and connection. Set `api_metadata_cache_time` in seconds
to change the duration, or set it to `0` to disable metadata caching. Regular
API calls do not use this metadata cache. Large documents may require a higher
`response_max_bytes` setting (64 KiB by default). JSON responses are indented in
tool messages when the formatted body fits within that limit.

By default the agent can use `GET` and `HEAD` on any valid path under the
connection's base URL. Set `request_paths_allowed` to restrict the routes and
`request_methods_allowed` to change the allowed methods. These limits apply
to API calls; they do not block access to the configured metadata document.

Base URLs and relative paths can contain literal asterisks, for example a
`3.*` API version segment. The tool sends the asterisk unchanged for the API
server to interpret; it does not expand paths or bypass the request allowlists.