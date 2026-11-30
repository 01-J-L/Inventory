<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\App;
use App\Core\View;
use Tests\TestCase;

/**
 * Phase 5 reusable components: escaping, pagination links, filters, fields.
 */
final class ComponentsTest extends TestCase
{
    public function setUp(): void
    {
        App::setBasePath('/naturganic-pos/public');
        App::setRouter(null);
        $_SESSION = [];
    }

    public function tearDown(): void
    {
        App::setRequest(null);
        App::setBasePath('');
    }

    public function testBackButtonKeepsReferrerFiltersAndHasAListingFallback(): void
    {
        $html = View::component('back_button', ['label' => 'Back to Products', 'fallbackRoute' => 'products.index']);
        $this->assertContains('← Back to Products', $html);
        $this->assertContains('href="/naturganic-pos/public/products"', $html, 'directly opened forms use the listing fallback');

        App::setRequest(new \App\Core\Request('GET', '/products/create', [], [], [
            'HTTP_HOST' => 'localhost',
            'HTTP_REFERER' => 'http://localhost/naturganic-pos/public/products?q=tea&page=2',
        ]));
        $fromList = View::component('back_button', ['label' => 'Back to Products', 'fallbackRoute' => 'products.index']);
        $this->assertContains('http://localhost/naturganic-pos/public/products?q=tea&amp;page=2', $fromList, 'search and page survive');
        $this->assertNotContains('onclick', $fromList);
    }

    public function testDataTableEscapesCellsAndShowsEmptyMessage(): void
    {
        $html = View::component('data_table', [
            'columns' => [['key' => 'name', 'label' => 'Name'], ['key' => 'qty', 'label' => 'Qty', 'align' => 'end']],
            'rows' => [['name' => '<img src=x onerror=alert(1)>', 'qty' => 5]],
        ]);
        $this->assertContains('&lt;img src=x onerror=alert(1)&gt;', $html);
        $this->assertNotContains('<img src=x', $html);
        $this->assertContains('data-label="Qty"', $html, 'labels for the stacked mobile layout');
        $this->assertContains('text-right', $html);

        $empty = View::component('data_table', ['columns' => [['key' => 'a', 'label' => 'A']], 'rows' => [], 'empty' => 'Nothing here yet.']);
        $this->assertContains('Nothing here yet.', $empty);
    }

    public function testPaginationKeepsFiltersAndMarksTheCurrentPage(): void
    {
        $html = View::component('pagination', [
            'pager' => ['page' => 5, 'last_page' => 12, 'total' => 230, 'per_page' => 20],
            'route' => 'account.activity',
            'query' => ['result' => 'failed', 'q' => 'a&b'],
        ]);
        $this->assertContains('Showing 81–100 of 230', $html);
        $this->assertContains('/naturganic-pos/public/account/activity?result=failed&amp;q=a%26b&amp;page=6', $html, 'next link keeps filters, escaped');
        $this->assertContains('aria-current="page">5<', $html);
        $this->assertContains('…', $html, 'long ranges are shortened');
        foreach ([1, 4, 6, 12] as $p) {
            $this->assertContains("page={$p}\"", $html);
        }
        $this->assertNotContains('page=8"', $html);

        $single = View::component('pagination', ['pager' => ['page' => 1, 'last_page' => 1, 'total' => 3, 'per_page' => 20], 'route' => 'account.activity', 'query' => []]);
        $this->assertNotContains('<nav', $single, 'no page links when everything fits');
    }

    public function testFiltersEscapeValuesAndOfferClear(): void
    {
        $html = View::component('filters', [
            'route' => 'account.activity',
            'query' => ['q' => '"><script>x</script>', 'result' => 'failed'],
            'fields' => [
                ['name' => 'q', 'label' => 'Search', 'type' => 'search'],
                ['name' => 'result', 'label' => 'Result', 'type' => 'select', 'options' => ['all' => 'All', 'failed' => 'Failed']],
            ],
        ]);
        $this->assertNotContains('<script>x</script>', $html);
        $this->assertContains('value="failed" selected', $html);
        $this->assertContains('>Clear<', $html);
        $this->assertContains('method="get"', $html, 'filters are bookmarkable GET forms');
    }

    public function testFormFieldShowsErrorAndHelpAccessibly(): void
    {
        $html = View::component('form_field', ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'value' => 'bad', 'error' => 'Email must be valid.', 'help' => 'Work email', 'required' => true]);
        $this->assertContains('input-error', $html);
        $this->assertContains('aria-invalid="true"', $html);
        $this->assertContains('aria-describedby="field-email-help field-email-error"', $html);
        $this->assertContains('Email must be valid.', $html);

        $pw = View::component('form_field', ['name' => 'password', 'label' => 'Password', 'type' => 'password', 'value' => 'secret']);
        $this->assertNotContains('secret', $pw, 'password fields never echo a value');
    }

    public function testStatCardAndIconsAreSafe(): void
    {
        $html = View::component('stat_card', ['label' => 'Sales <b>', 'value' => '₱1,000.00', 'icon' => 'cart', 'tone' => 'bogus']);
        $this->assertContains('Sales &lt;b&gt;', $html);
        $this->assertContains('stat-primary', $html, 'unknown tone falls back');
        $this->assertContains('<svg class="icon"', icon('nonexistent-icon'), 'unknown icon falls back to a default');
    }
}
