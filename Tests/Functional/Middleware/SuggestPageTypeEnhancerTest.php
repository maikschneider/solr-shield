<?php

declare(strict_types=1);

namespace MaikSchneider\SolrShield\Tests\Functional\Middleware;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The suggest page type is mapped to a path suffix by a `PageType` route
 * enhancer, so suggest requests carry no `type` query parameter.
 */
final class SuggestPageTypeEnhancerTest extends AbstractMiddlewareTestCase
{
    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/solr_shield/Tests/Functional/Middleware/Fixtures/Sites/pagetype' => 'typo3conf/sites',
    ];

    #[Test]
    public function signedSuggestRequestOnMappedPathPasses(): void
    {
        $ss = $this->signedPayload('tx_solr%5BadditionalFilters%5D%5B0%5D=type%3Apages');

        $query = $this->echoed($this->request('/search/suggest.json?_ss=' . rawurlencode($ss) . '&tx_solr%5BqueryString%5D=fo'))['query'];

        self::assertSame(['tx_solr' => ['queryString' => 'fo', 'additionalFilters' => ['type:pages']]], $query);
    }

    #[Test]
    public function signedSuggestRequestOnMappedRootPathPasses(): void
    {
        $response = $this->request('/suggest.json?_ss=' . rawurlencode($this->signedPayload('')) . '&tx_solr%5BqueryString%5D=fo');

        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rejectedRequests(): array
    {
        return [
            'unsigned suggest' => ['/search/suggest.json?tx_solr%5BqueryString%5D=fo'],
            'unsigned suggest without parameters' => ['/search/suggest.json'],
            'typed query on another mapped type' => ['/search/feed.xml?tx_solr%5BqueryString%5D=fo&_ss=SIGNED'],
            'typed query on a regular page' => ['/search/?tx_solr%5BqueryString%5D=fo&_ss=SIGNED'],
            'typed query on an unmapped suffix' => ['/search/notsuggest.json?tx_solr%5BqueryString%5D=fo&_ss=SIGNED'],
        ];
    }

    #[Test]
    #[DataProvider('rejectedRequests')]
    public function rejectedRequestIsForbidden(string $uri): void
    {
        $uri = str_replace('SIGNED', rawurlencode($this->signedPayload('')), $uri);

        $this->assertForbidden($this->request($uri));
    }
}
