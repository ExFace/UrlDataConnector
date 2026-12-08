<?php
namespace exface\UrlDataConnector\Tests\PHPUnit\Unit\AI;

use exface\Core\Exceptions\InvalidArgumentException;
use exface\UrlDataConnector\AI\Common\WebRequestPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Verifies API version selectors are sent literally without widening the request allowlist.
 */
class WebRequestPolicyWildcardTest extends TestCase
{
    /**
     * Retains asterisk version segments in both base URLs and relative paths.
     */
    public function testBuildsRequestsWithLiteralAsteriskVersionSegments(): void
    {
        foreach ([false, true] as $odata) {
            $policy = new WebRequestPolicy($odata);
            foreach ([
                ['https://api.example.test/tickets/3.*/', 'tickets/details'],
                ['https://api.example.test/', 'tickets/3.*/tickets/details'],
            ] as [$base, $path]) {
                $request = $policy->buildRequest($base, 'GET', $path, ['ids' => '42'], [], [], null);

                self::assertSame(
                    'https://api.example.test/tickets/3.*/tickets/details?ids=42',
                    (string) $request->getUri()
                );
                $policy->checkEffectiveRequest($request, $request, null, null, null);
            }
        }
    }

    /**
     * An asterisk in a request does not match an exact allowlist entry for another path.
     */
    public function testAsteriskDoesNotBypassEndpointAllowlist(): void
    {
        $policy = new WebRequestPolicy();
        $policy->checkPath('tickets/3.*/details');

        $this->expectException(InvalidArgumentException::class);
        $policy->checkEndpoint('GET', 'tickets/3.*/details', ['GET'], ['tickets/3.1/details']);
    }
}
