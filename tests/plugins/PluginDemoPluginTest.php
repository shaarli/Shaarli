<?php

namespace Shaarli\Plugin\DemoPlugin;

use DateTime;
use Shaarli\Bookmark\Bookmark;
use Shaarli\Config\ConfigManager;
use Shaarli\Formatter\BookmarkRawFormatter;
use Shaarli\Plugin\PluginManager;
use Shaarli\TestCase;

require_once 'plugins/demo_plugin/demo_plugin.php';

/**
 * Class PluginDemoPluginTest
 * Unit test for the custom link field of the demo plugin
 */
class PluginDemoPluginTest extends TestCase
{
    /** @var BookmarkRawFormatter */
    protected $formatter;

    /** @var Bookmark */
    protected $bookmark;

    protected function setUp(): void
    {
        PluginManager::$PLUGINS_PATH = 'plugins';
        $this->formatter = new BookmarkRawFormatter(new ConfigManager('tests/utils/config/configJson'), true);
        $this->bookmark = (new Bookmark())->fromArray([
            'id' => 1,
            'shorturl' => 'abcdef',
            'url' => 'http://randomstr.com/test',
            'title' => 'Test',
            'tags' => '',
            'created' => new DateTime(),
        ]);
    }

    protected function tearDown(): void
    {
        unset($_POST['lf_stuff']);
    }

    /**
     * The custom field must still be there once the hook data has been converted back to a Bookmark.
     */
    public function testCustomFieldIsSaved(): void
    {
        $_POST['lf_stuff'] = 'fish & chips';
        $link = $this->saveLink();

        $data = hook_demo_plugin_render_editlink(['link' => escape($link)]);
        static::assertStringContainsString('value="fish &amp; chips"', $data['edit_link_plugin'][0]);

        $data = hook_demo_plugin_render_linklist(['links' => [$link]]);
        static::assertContains('Demo Stuff: fish &amp; chips', $data['links'][0]['link_plugin']);
    }

    /**
     * The hook is called without the form when a link is pinned: the existing value must be kept.
     */
    public function testCustomFieldIsKeptWithoutForm(): void
    {
        $_POST['lf_stuff'] = '0';
        $this->saveLink();
        unset($_POST['lf_stuff']);
        $link = $this->saveLink();

        $data = hook_demo_plugin_render_editlink(['link' => escape($link)]);
        static::assertStringContainsString('value="0"', $data['edit_link_plugin'][0]);
    }

    /**
     * Saving the form with an empty field must remove the existing value.
     */
    public function testCustomFieldCanBeEmptied(): void
    {
        $_POST['lf_stuff'] = 'stuff';
        $this->saveLink();
        $_POST['lf_stuff'] = '';
        $link = $this->saveLink();

        $data = hook_demo_plugin_render_editlink(['link' => escape($link)]);
        static::assertStringContainsString('value=""', $data['edit_link_plugin'][0]);

        $data = hook_demo_plugin_render_linklist(['links' => [$link]]);
        static::assertSame([' DEMO \o/'], $data['links'][0]['link_plugin']);
    }

    /**
     * A link without custom field, e.g. a new one, is displayed with an empty field.
     */
    public function testCustomFieldNotSet(): void
    {
        $data = hook_demo_plugin_render_editlink(['link' => ['title' => 'Test']]);
        static::assertStringContainsString('value=""', $data['edit_link_plugin'][0]);
    }

    /**
     * Same process as the controllers: Bookmark -> array -> save_link hook -> Bookmark.
     */
    protected function saveLink(): array
    {
        $data = hook_demo_plugin_save_link($this->formatter->format($this->bookmark));
        $this->bookmark->fromArray($data);
        $this->bookmark->validate();

        return $this->formatter->format($this->bookmark);
    }
}
