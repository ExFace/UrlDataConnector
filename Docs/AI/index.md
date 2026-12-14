# Calling web APIs from an AI agent

Set `data_source` in the `WebAPITool` configuration to an HTTP data source alias. For OpenAPI,
set `swagger_url` on the connection to the OpenAPI JSON document. OData
connections use the service's `$metadata` endpoint unless `metadata_url` is
set. The document may be outside the API base path, but its URL must use the
same scheme (HTTP or HTTPS), host, and port as the API base URL. The URL is
visible to the model, so keep credentials on the connection.

If the referenced data source has no connection or its connection cannot be found,
the LLM and MCP adapters advertise `WebRequestTool` and `WebAPITool`
with a disabled warning naming the data source and
asking the designer to configure its data connection. The regular description
follows the warning, so the agent can explain why it cannot use the tool.
Connection-dependent API metadata rules are unavailable
until a connection is configured. These missing-connection conditions are logged
as warnings and do not prevent the agent from starting or using its other tools.
Failures reported by the platform as missing-connection exceptions (including an
invalid or missing connector prototype) use this warning behavior.

Any other exception or PHP error while loading or validating the connection
also disables only the affected tool. The adapter output explains
that the data source connection could not be initialized and direct the designer
to the workbench logs. The full error is logged as a warning; internal error
messages are not sent to the model. The agent can continue using its other tools.
Actual tool calls check availability before using the connection. A disabled tool
returns a normal tool error with its recorded reason instead of sending a request.
Other errors during tool calls retain their normal tool-error handling.

Both tools use the shared availability API: `isDisabled()` checks prerequisites,
and `getDisabledReason()` returns the recorded explanation. `getDescription()`
returns only the normal description without checking availability. Adapters check
`isDisabled()` and combine the description with either the disabled reason or the
rules; disabled tools' rules are not evaluated. The connection accessor loads and
validates the connection once per configured tool instance, caches successful
connections, and records failures via `setDisabled()`. `isDisabled()` checks the
explicit state and connection availability; it does not build or cache rules.
Rules are generated separately using the cached connection. Repeated reads do not
repeat connection lookups or warning logs.
`setDisabled(true, $reason)` can disable the tool explicitly without opening a
connection. `setDisabled(false, '')` clears a disabled state and allows a failed
initialization to be retried on the next availability check.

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