<?php
namespace exface\UrlDataConnector\AI;

use axenox\GenAI\Common\AiToolResultString;
use exface\Core\CommonLogic\Debugger\HttpMessageDebugger;
use exface\Core\CommonLogic\Filesystem\InMemoryFile;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\DataTypes\MimeTypeDataType;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Retains a sanitized Markdown response and, when requested, a validated attachment.
 */
class AiToolResultHttpResponse extends AiToolResultString
{
    /**
     * Renders only approved response headers and a bounded preview of supported text bodies.
     *
     * @param callable(string): bool $removeHeader
     */
    public static function fromResponse(WorkbenchInterface $workbench, DataTypeInterface $type, ResponseInterface $response, callable $removeHeader, int $maxBytes, ?string $explanation = null, bool $metadata = false): self
    {
        $renderer = new class extends HttpMessageDebugger {
            /**
             * Uses the debugger's header formatting on a safe view of the response.
             */
            public function render(ResponseInterface $response, callable $removeHeader, int $maxBytes, ?string $explanation, bool $metadata): string
            {
                $headers = [];
                foreach (['Content-Type', 'Content-Language', 'Retry-After'] as $name) {
                    if ($removeHeader(strtolower($name))) {
                        continue;
                    }
                    $value = $response->getHeaderLine($name);
                    if ($value !== '' && strlen($value) <= 256 && ! $this->isSensitiveData($name, $value)) {
                        $headers[$name] = $value;
                    }
                }
                $safe = new Response($response->getStatusCode(), $headers);
                $markdown = $this->buildMarkdownResponseHeaders($safe);
                $disposition = trim(explode(';', $response->getHeaderLine('Content-Disposition'), 2)[0]);
                if (! $metadata && strcasecmp($disposition, 'attachment') === 0) {
                    return ($explanation === null ? '' : $explanation . "\n\n") . $markdown
                        . "\nThe server marked this response as a file, so its body is not shown in text mode.";
                }
                $body = $response->getBody();
                $contentType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'), 2)[0]));
                $isJson = $contentType === 'application/json' || str_ends_with($contentType, '+json');
                $isXml = $metadata && (in_array($contentType, ['application/xml', 'text/xml'], true) || str_ends_with($contentType, '+xml'));
                if ($body->isReadable() && ($contentType === 'text/plain' || $isJson || $isXml)) {
                    if ($body->isSeekable()) {
                        $body->rewind();
                    }
                    $preview = $body->read($maxBytes);
                    if (($body->eof() || $body->read(1) === '' && $body->eof()) && preg_match('//u', $preview)) {
                        if ($preview !== '') {
                            $language = 'text';
                            if ($isJson) {
                                try {
                                    json_decode($preview, false, 512, JSON_THROW_ON_ERROR);
                                    $language = 'json';
                                    $preview = $this->formatJson($preview, $maxBytes);
                                } catch (\JsonException $error) {
                                    $markdown .= "\nCould not pretty-print JSON: " . $error->getMessage() . '.';
                                }
                            }
                            preg_match_all('/`+/', $preview, $matches);
                            $fence = str_repeat('`', max(3, ...array_map(static fn(string $run): int => strlen($run) + 1, ['', ...$matches[0]])));
                            $markdown .= "\n" . $fence . $language . "\n" . $preview . "\n" . $fence;
                        }
                    } else {
                        $markdown .= "\nResponse body omitted: too large or not valid UTF-8.";
                    }
                } elseif ($body->getSize() !== 0) {
                    $markdown .= "\nResponse body omitted: unsupported media type or unreadable body.";
                }
                return ($explanation === null ? '' : $explanation . "\n\n") . $markdown;
            }

            /**
             * Indents valid JSON without re-encoding numbers, strings, or object keys.
             */
            private function formatJson(string $json, int $maxBytes): string
            {
                // Match complete strings before structural tokens, so punctuation inside strings stays untouched.
                if (preg_match_all('~"(?:[^"\\\\]++|\\\\.)*+"|[{}\[\],:]|[^ \t\r\n"{}\[\],:]++~', $json, $matches) === false) {
                    return $json;
                }
                $formatted = '';
                $depth = 0;
                $previous = '';
                foreach ($matches[0] as $token) {
                    if ($token === '}' || $token === ']') {
                        --$depth;
                        if ($previous !== '{' && $previous !== '[') {
                            $formatted .= "\n" . str_repeat(' ', $depth * 2);
                        }
                    } elseif ($previous === '{' || $previous === '[' || $previous === ',') {
                        $formatted .= "\n" . str_repeat(' ', $depth * 2);
                    } elseif ($previous === ':') {
                        $formatted .= ' ';
                    }
                    $formatted .= $token;
                    if (strlen($formatted) > $maxBytes) {
                        return $json;
                    }
                    if ($token === '{' || $token === '[') {
                        ++$depth;
                    }
                    $previous = $token;
                }
                return $formatted;
            }

            /**
             * {@inheritDoc}
             * @see HttpMessageDebugger::escapeMardownTableCellContents()
             */
            protected function escapeMardownTableCellContents(string $text): string
            {
                return parent::escapeMardownTableCellContents(MarkdownDataType::escapeCodeInline($text));
            }
        };
        return new self($workbench, $renderer->render($response, $removeHeader, $maxBytes, $explanation, $metadata), $type);
    }

    /**
     * Returns a successful response as a bounded tool-result file, without printing its contents.
     *
     * @param string[] $allowedMimeTypes
     */
    public static function fromAttachment(WorkbenchInterface $workbench, DataTypeInterface $type, ResponseInterface $response, array $allowedMimeTypes, int $maxBytes, ?string $explanation = null): self
    {
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300 || $status === 206) {
            throw new InvalidArgumentException('Expected a complete file response; received HTTP ' . $status . '.');
        }
        $body = $response->getBody();
        if (! $body->isReadable()) {
            throw new InvalidArgumentException('The response file could not be read.');
        }
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $contents = $body->read($maxBytes);
        if (! $body->eof() && ($body->read(1) !== '' || ! $body->eof())) {
            throw new InvalidArgumentException('The response file exceeded the byte limit or could not be read in full.');
        }
        if ($contents === '') {
            throw new InvalidArgumentException('The response did not contain a file.');
        }
        if (! function_exists('finfo_open')) {
            throw new InvalidArgumentException('The server cannot verify response file types.');
        }
        $detectedMime = MimeTypeDataType::findMimeTypeOfString($contents);
        $detected = $detectedMime === false ? '' : strtolower(trim(explode(';', $detectedMime, 2)[0]));
        $declared = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'), 2)[0]));
        if ($detected === '' || $detected === 'application/octet-stream' || ! in_array($detected, $allowedMimeTypes, true)
            || ($declared !== '' && $declared !== 'application/octet-stream' && $declared !== $detected)) {
            throw new InvalidArgumentException('The response does not match an allowed attachment file type.');
        }
        $filename = 'response.' . MimeTypeDataType::guessExtensionOfMimeType($detected, 'bin');
        $file = new InMemoryFile($contents, $filename, $detected);
        $summary = 'HTTP ' . $status . ': ' . $filename . ' (' . $detected . ', ' . strlen($contents) . ' bytes).';
        return new self($workbench, ($explanation === null ? '' : $explanation . "\n\n") . $summary, $type, attachments: [$file]);
    }
}
