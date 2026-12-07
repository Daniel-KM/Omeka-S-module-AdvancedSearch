<?php declare(strict_types=1);

namespace AdvancedSearchTest\Querier;

use AdvancedSearch\Querier\FallbackQuerier;
use AdvancedSearch\Querier\InternalQuerier;
use AdvancedSearch\Querier\QuerierInterface;
use AdvancedSearch\Query;
use AdvancedSearch\Response;
use PHPUnit\Framework\TestCase;

/**
 * The query keeps the fallback querier, so its later requests, like all the ids
 * of the results, use the engine, not the unprepared internal querier.
 */
class FallbackQuerierTest extends TestCase
{
    protected function engineQuerier(): QuerierInterface
    {
        $querier = $this->createMock(QuerierInterface::class);
        // Like AbstractQuerier::setQuery().
        $querier->method('setQuery')->willReturnCallback(function (Query $query) use ($querier) {
            $query->setQuerier($querier);
            return $querier;
        });
        $querier->method('queryAllResourceIds')->willReturn(['items' => [12, 34]]);
        return $querier;
    }

    public function testQueryKeepsTheFallbackQuerier(): void
    {
        $fallback = new FallbackQuerier($this->engineQuerier(), new InternalQuerier());
        $query = new Query();
        $fallback->setQuery($query);

        $this->assertSame($fallback, $query->getQuerier());
    }

    public function testAllResourceIdsComeFromTheEngine(): void
    {
        $fallback = new FallbackQuerier($this->engineQuerier(), new InternalQuerier());
        $query = new Query();
        $fallback->setQuery($query);
        $response = (new Response())->setQuery($query);

        $this->assertSame([12, 34], $response->getAllResourceIds('items'));
    }
}
