<?php declare(strict_types=1);

namespace AdvancedSearchTest\Controller\Admin;

use AdvancedSearch\Controller\Admin\SearchConfigController;
use AdvancedSearchTest\AdvancedSearchTestTrait;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * The options of the autosuggestion have their own tab, but are stored with the
 * search field "q".
 *
 * @group controller
 */
class AutosuggestSettingsTest extends AbstractHttpControllerTestCase
{
    use AdvancedSearchTestTrait;

    protected function call(string $method, array $data): array
    {
        $controller = $this->getServiceLocator()->get('ControllerManager')->get(SearchConfigController::class);
        $reflection = new \ReflectionMethod($controller, $method);
        $reflection->setAccessible(true);
        return $reflection->invoke($controller, $data);
    }

    public function testAutosuggestSettingsRoundTrip(): void
    {
        $settings = [
            'q' => [
                'label' => 'Search',
                'suggester' => '2',
                'suggest_url' => 'https://example.org/suggest',
                'suggest_url_param_name' => 'suggest.q',
                'suggest_fill_input' => '1',
            ],
        ];

        $data = $this->call('prepareDataForForm', $settings);
        $this->assertSame(['label' => 'Search'], $data['q']);
        $this->assertSame([
            'suggester' => '2',
            'suggest_url' => 'https://example.org/suggest',
            'suggest_url_param_name' => 'suggest.q',
            'suggest_fill_input' => '1',
        ], $data['autosuggest']);

        $saved = $this->call('prepareDataToSave', $data);
        $this->assertArrayNotHasKey('autosuggest', $saved);
        $this->assertEquals($settings['q'], $saved['q']);
    }

    public function testOldValueOfPartialWordSearchIsConverted(): void
    {
        foreach (['0' => '', '1' => 'anywhere', 'start' => 'start', 'anywhere' => 'anywhere', 'x' => ''] as $old => $new) {
            $data = $this->call('prepareDataForForm', ['q' => ['default_search_partial_word' => (string) $old]]);
            $this->assertSame($new, $data['q']['default_search_partial_word']);
        }
    }
}
