<?php declare(strict_types=1);

namespace AdvancedSearchTest\Api;

use AdvancedSearchTest\AdvancedSearchTestTrait;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * A variant of a search config is a full copy that follows the changes of its
 * parent for the options that it does not customize.
 */
class SearchConfigVariantTest extends AbstractHttpControllerTestCase
{
    use AdvancedSearchTestTrait;

    protected $configIds = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function tearDown(): void
    {
        foreach (array_reverse($this->configIds) as $id) {
            try {
                $this->api()->delete('search_configs', $id);
            } catch (\Exception $e) {
            }
        }
        parent::tearDown();
    }

    protected function create(string $slug, array $data)
    {
        $config = $this->api()->create('search_configs', $data + [
            'o:name' => $slug,
            'o:slug' => $slug,
            'o:search_engine' => ['o:id' => $this->internalSearchEngine()->id()],
            'o:form_adapter' => 'main',
        ])->getContent();
        $this->configIds[] = $config->id();
        return $config;
    }

    public function testVariantIsACopyThatFollowsItsParent(): void
    {
        $parent = $this->create('test-parent', ['o:settings' => [
            'results' => ['per_page' => 10],
            'facet' => ['facets' => ['categorie' => ['field' => 'categorie', 'label' => 'Category']]],
        ]]);
        $variant = $this->create('test-variant', ['o:parent' => ['o:id' => $parent->id()]]);
        $this->assertSame($parent->id(), $variant->parent()->id());
        $this->assertSame($parent->settings(), $variant->settings());

        // Customize the variant, then update the parent.
        $settings = $variant->settings();
        $settings['facet']['facets']['categorie']['label'] = 'Genre du titre';
        $this->api()->update('search_configs', $variant->id(), ['o:settings' => $settings], [], ['isPartial' => true]);
        $settings = $parent->settings();
        $settings['results']['per_page'] = 25;
        $settings['facet']['facets']['categorie']['field'] = 'dcterms:type';
        $this->api()->update('search_configs', $parent->id(), ['o:settings' => $settings], [], ['isPartial' => true]);

        $this->getEntityManager()->clear();
        $variant = $this->api()->read('search_configs', $variant->id())->getContent();
        $this->assertSame(25, $variant->subSetting('results', 'per_page'));
        $this->assertSame(['field' => 'dcterms:type', 'label' => 'Genre du titre'], $variant->settings()['facet']['facets']['categorie']);
    }

    public function testNoVariantOfVariantAndNoDeletionOfParent(): void
    {
        $parent = $this->create('test-parent-2', ['o:settings' => ['results' => ['per_page' => 10]]]);
        $variant = $this->create('test-variant-2', ['o:parent' => ['o:id' => $parent->id()]]);

        try {
            $this->create('test-variant-3', ['o:parent' => ['o:id' => $variant->id()]]);
            $this->fail('A variant of a variant should be refused.');
        } catch (\Omeka\Api\Exception\ValidationException $e) {
            $this->assertStringContainsString('variant', json_encode($e->getErrorStore()->getErrors()));
        }

        $this->expectException(\Omeka\Api\Exception\ValidationException::class);
        $this->api()->delete('search_configs', $parent->id());
    }

    public function testSiteManagerCanEditOnlyTheVariantsOfItsSites(): void
    {
        $parent = $this->create('test-parent-acl', ['o:settings' => ['results' => ['per_page' => 10]]]);
        $variant = $this->create('test-variant-acl', ['o:parent' => ['o:id' => $parent->id()]]);
        $otherVariant = $this->create('test-variant-acl-other', ['o:parent' => ['o:id' => $parent->id()]]);

        $user = $this->api()->create('users', [
            'o:email' => 'site-admin-acl@example.org',
            'o:name' => 'Editor',
            'o:role' => 'editor',
            'o:is_active' => true,
        ])->getContent();
        $site = $this->api()->create('sites', [
            'o:slug' => 'test-site-acl',
            'o:title' => 'Test site',
            'o:theme' => 'default',
            'o:site_permission' => [['o:user' => ['o:id' => $user->id()], 'o:role' => 'admin']],
        ])->getContent();
        try {
            $siteSettings = $this->getServiceLocator()->get('Omeka\Settings\Site');
            $siteSettings->setTargetId($site->id());
            $siteSettings->set('advancedsearch_configs', [$variant->id()]);

            $entityManager = $this->getEntityManager();
            $userEntity = $entityManager->find(\Omeka\Entity\User::class, $user->id());
            $this->getServiceLocator()->get('Omeka\AuthenticationService')->getStorage()->write($userEntity);
            $acl = $this->getServiceLocator()->get('Omeka\Acl');
            $find = fn ($id) => $entityManager->find(\AdvancedSearch\Entity\SearchConfig::class, $id);

            $this->assertTrue($acl->userIsAllowed($find($variant->id()), 'update'));
            $this->assertFalse($acl->userIsAllowed($find($otherVariant->id()), 'update'));
            $this->assertFalse($acl->userIsAllowed($find($parent->id()), 'update'));
            $this->assertFalse($acl->userIsAllowed(\AdvancedSearch\Controller\Admin\SearchConfigController::class, 'add'));

            $this->dispatch('/admin/search-manager/config/' . $variant->id() . '/edit');
            $this->assertResponseStatusCode(200);
            $this->assertQueryCount('input[name="settings[o:name]"]', 0);
            $this->reset();
            $this->getServiceLocator()->get('Omeka\AuthenticationService')->getStorage()->write($userEntity);
            $this->dispatch('/admin/search-manager/config/' . $parent->id() . '/edit');
            $this->assertResponseStatusCode(403);
        } finally {
            $this->loginAdmin();
            $this->api()->delete('sites', $site->id());
            $this->api()->delete('users', $user->id());
        }
    }

    /**
     * The edit form writes the settings without the api, so it propagates too.
     */
    public function testSaveOfParentFromEditFormUpdatesVariants(): void
    {
        $parent = $this->create('test-parent-form', ['o:settings' => ['results' => ['pagination_per_page' => 10]]]);
        $variant = $this->create('test-variant-form', ['o:parent' => ['o:id' => $parent->id()]]);
        $url = '/admin/search-manager/config/' . $parent->id() . '/edit';

        $this->dispatch($url);
        $this->assertResponseStatusCode(200);
        $dom = new \DOMDocument();
        @$dom->loadHTML($this->getResponse()->getContent());
        $xpath = new \DOMXPath($dom);
        $pairs = [];
        $form = $xpath->query('//form[@id="search-config-edit-form"]')->item(0);
        foreach ($xpath->query('.//input[@name] | .//select[@name] | .//textarea[@name]', $form) as $element) {
            $name = $element->getAttribute('name');
            if (in_array($element->getAttribute('type'), ['checkbox', 'radio'], true) && !$element->hasAttribute('checked')) {
                continue;
            }
            if ($element->nodeName === 'select') {
                foreach ($xpath->query('.//option[@selected]', $element) as $option) {
                    $pairs[] = rawurlencode($name) . '=' . rawurlencode($option->getAttribute('value'));
                }
                continue;
            }
            $value = $element->nodeName === 'textarea' ? $element->textContent : $element->getAttribute('value');
            $pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $post);
        $post['results']['pagination_per_page'] = '25';

        // Keep the session for the csrf token.
        $this->reset(true);
        $this->loginAdmin();
        $this->dispatch($url, 'POST', $post);
        $this->assertResponseStatusCode(302);

        $this->getEntityManager()->clear();
        $parent = $this->api()->read('search_configs', $parent->id())->getContent();
        $variant = $this->api()->read('search_configs', $variant->id())->getContent();
        $this->assertSame(25, (int) $parent->subSetting('results', 'pagination_per_page'));
        $this->assertSame(25, (int) $variant->subSetting('results', 'pagination_per_page'));
    }

    public function testAddItemOfParentFromNotice(): void
    {
        $facets = [
            'categorie' => ['field' => 'categorie', 'label' => 'Category'],
            'datation' => ['field' => 'datation', 'label' => 'Date'],
        ];
        $parent = $this->create('test-parent-add', ['o:settings' => ['facet' => ['facets' => $facets]]]);
        $variant = $this->create('test-variant-add', ['o:parent' => ['o:id' => $parent->id()]]);
        $this->api()->update('search_configs', $variant->id(), ['o:settings' => ['facet' => ['facets' => ['datation' => $facets['datation']]]]], [], ['isPartial' => true]);

        $this->dispatch('/admin/search-manager/config/' . $variant->id() . '/edit');
        $dom = new \DOMDocument();
        @$dom->loadHTML($this->getResponse()->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//form[contains(@class, "variant-add-item")]')->length);
        $csrf = $xpath->query('//form[contains(@class, "variant-add-item")]//input[@name="confirmform_csrf"]')->item(0)->getAttribute('value');

        $this->reset(true);
        $this->loginAdmin();
        $this->dispatch('/admin/search-manager/config/' . $variant->id() . '/add-parent-item', 'POST', [
            'list' => 'facet/facets',
            'name' => 'categorie',
            'confirmform_csrf' => $csrf,
        ]);
        $this->assertResponseStatusCode(302);

        $this->getEntityManager()->clear();
        $variant = $this->api()->read('search_configs', $variant->id())->getContent();
        $this->assertSame(['categorie', 'datation'], array_keys($variant->settings()['facet']['facets']));
    }
}
