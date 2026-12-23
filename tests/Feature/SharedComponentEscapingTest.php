<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SharedComponentEscapingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string MESSAGE = "Tom & Jerry's <b>order</b>";

    private const string ESCAPED_ONCE = 'Tom &amp; Jerry&#039;s &lt;b&gt;order&lt;/b&gt;';

    public function test_plain_text_slots_are_escaped_exactly_once(): void
    {
        foreach (['alert', 'button', 'empty-state'] as $component) {
            $this->blade('<x-'.$component.'>{{ $message }}</x-'.$component.'>', ['message' => self::MESSAGE])
                ->assertSee(self::ESCAPED_ONCE, false)
                ->assertDontSee('&amp;amp;', false)
                ->assertDontSee('&amp;#039;', false)
                ->assertDontSee('<b>order</b>', false);
        }
    }

    public function test_markup_slots_render_as_markup_and_plain_text_is_still_translated(): void
    {
        $this->blade('<x-empty-state title="{{ $title }}"><a href="/spot-check">{{ $label }}</a></x-empty-state>', ['title' => "Nothing & nobody's here", 'label' => 'Run & check'])
            ->assertSee('<a href="/spot-check">Run &amp; check</a>', false)
            ->assertSee('Nothing &amp; nobody&#039;s here', false)
            ->assertDontSee('&amp;amp;', false);

        app()->setLocale('bg');
        $this->blade('<x-button>{{ __("Save user") }}</x-button><x-alert>Save user</x-alert>')
            ->assertDontSee('Save user');
    }

    public function test_card_renders_an_optional_semantic_element_and_defaults_to_div(): void
    {
        $this->blade('<x-card as="article" class="grid gap-3">Body</x-card>')
            ->assertSee('<article class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900 grid gap-3">', false)
            ->assertSee('</article>', false);
        $this->blade('<x-card as="script" padding="p-6">Body</x-card>')
            ->assertSee('<div class="rounded-xl border border-slate-200 bg-white p-6', false)
            ->assertDontSee('<script', false);
    }

    public function test_flashed_status_with_ampersand_and_apostrophe_renders_once_escaped_in_layout_and_page_alerts(): void
    {
        [$user] = $this->userWithStore(true);

        $this->actingAs($user)->withSession(['status' => self::MESSAGE])
            ->get(route('print-queue.drift-audit'))
            ->assertOk()
            ->assertSee('<div class="rounded-xl border p-4', false)
            ->assertSee(self::ESCAPED_ONCE, false)
            ->assertDontSee('&amp;amp;', false)
            ->assertDontSee('&amp;#039;', false)
            ->assertDontSee('<b>order</b>', false);
    }
}
