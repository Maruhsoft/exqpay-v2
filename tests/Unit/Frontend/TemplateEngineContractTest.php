<?php
declare(strict_types=1);

namespace Exqpay\Tests\Unit\Frontend;

use PHPUnit\Framework\TestCase;

final class TemplateEngineContractTest extends TestCase
{
    public function testEveryFrontendSurfaceUsesTheSameEngineMount(): void
    {
        $root = dirname(__DIR__, 3) . '/public';
        $views = [
            'index.html' => 'public',
            'customer/index.html' => 'customer',
            'admin/index.html' => 'admin',
            'customer/compliance.html' => 'customer-compliance',
            'admin/compliance.html' => 'admin-compliance',
            'auth/customer/index.html' => 'customer-auth',
            'auth/admin/index.html' => 'admin-auth',
        ];

        foreach ($views as $file => $view) {
            $html = file_get_contents($root . '/' . $file);
            self::assertIsString($html);
            self::assertStringContainsString('data-exq-view="' . $view . '"', $html, $file);
            self::assertStringContainsString('/assets/js/exq-ui.js', $html, $file);
            self::assertStringNotContainsString('<style', strtolower($html), $file);
            self::assertStringNotContainsString('assets/css/', $html, $file);
        }
    }

    public function testCentralEngineContainsSharedTokensAndDeclarativeComposer(): void
    {
        $engine = file_get_contents(dirname(__DIR__, 3) . '/public/assets/js/exq-ui.js');
        self::assertIsString($engine);
        foreach (['function compose(spec)', 'case \'grid\'', 'case \'card\'', 'case \'field\'', '--gold:#ffca28', '@media(max-width:680px)', 'function renderCustomer()', 'function renderAdmin()', 'function ask(title,label,options={})', 'withdrawal-filter', 'levelInput.value'] as $needle) {
            self::assertStringContainsString($needle, $engine);
        }
    }
}
