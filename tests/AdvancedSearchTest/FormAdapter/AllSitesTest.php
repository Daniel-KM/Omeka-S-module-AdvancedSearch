<?php declare(strict_types=1);

namespace AdvancedSearchTest\FormAdapter;

use AdvancedSearchTest\AdvancedSearchTestTrait;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * A search page may search in the resources of all sites.
 *
 * @group form-adapter
 */
class AllSitesTest extends AbstractHttpControllerTestCase
{
    use AdvancedSearchTestTrait;

    /**
     * @var \Omeka\Api\Representation\SiteRepresentation
     */
    protected $site;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $this->site = $this->api()->create('sites', [
            'o:title' => 'All sites',
            'o:slug' => 'all-sites-test',
            'o:theme' => 'default',
        ])->getContent();
    }

    public function tearDown(): void
    {
        $this->api()->delete('sites', $this->site->id());
        $this->logout();
        parent::tearDown();
    }

    protected function siteIdOfQuery(bool $allSites): ?int
    {
        $searchConfig = $this->api()->create('search_configs', [
            'o:name' => 'All sites',
            'o:slug' => 'all-sites-' . (int) $allSites,
            'o:search_engine' => ['o:id' => $this->internalSearchEngine()->id()],
            'o:form_adapter' => 'main',
            'o:settings' => ['request' => ['all_sites' => $allSites ? '1' : '0']],
        ])->getContent();
        try {
            return $searchConfig->formAdapter()->toResponse(['q' => 'test'], $this->site)->getQuery()->getSiteId();
        } finally {
            $this->api()->delete('search_configs', $searchConfig->id());
        }
    }

    public function testResultsAreLimitedToTheSiteByDefault(): void
    {
        $this->assertSame($this->site->id(), $this->siteIdOfQuery(false));
    }

    public function testResultsOfAllSites(): void
    {
        $this->assertNull($this->siteIdOfQuery(true));
    }
}
