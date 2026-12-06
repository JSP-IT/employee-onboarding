<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_responses_carry_security_headers(): void
    {
        User::factory()->create();
        $response = $this->get(route('login'))->assertOk();

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'same-origin');
    }

    public function test_signed_in_pages_are_not_cached(): void
    {
        $response = $this->actingAs($this->employee())->get(route('dashboard'))->assertOk();

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_pages_contain_no_inline_scripts_or_styles(): void
    {
        $admin = $this->admin();
        $plan = $this->plan($admin, $this->employee(), ['welcome_message' => 'Hello']);
        $html = $this->actingAs($admin)->get(route('plans.show', $plan))->assertOk()->getContent()
            .$this->actingAs($admin)->get(route('plans.create'))->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $html);
        $this->assertDoesNotMatchRegularExpression('/\sstyle="/i', $html);
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+="/i', $html);
    }

    public function test_forms_include_a_csrf_token(): void
    {
        User::factory()->create();

        $this->get(route('login'))->assertSee('name="_token"', false);
    }

    public function test_session_cookies_are_hardened(): void
    {
        $this->assertTrue(config('session.http_only'));
        $this->assertSame('strict', config('session.same_site'));
        $this->assertTrue(config('session.encrypt'));
    }

    public function test_passwords_are_hidden_from_serialization(): void
    {
        $user = $this->employee();

        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertArrayNotHasKey('remember_token', $user->toArray());
    }

    public function test_finnish_and_english_translations_have_the_same_keys(): void
    {
        $files = array_map(fn ($path) => basename($path, '.php'), glob(lang_path('en/*.php')) ?: []);
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $en = $this->flatten(require lang_path("en/{$file}.php"));
            $fi = $this->flatten(require lang_path("fi/{$file}.php"));
            if ($file === 'validation') {
                // English falls back to Laravel's built-in messages; Finnish defines them all.
                $fi = array_filter($fi, fn ($key) => str_starts_with($key, 'custom.') || str_starts_with($key, 'attributes.'), ARRAY_FILTER_USE_KEY);
            }
            $this->assertSame([], array_values(array_diff(array_keys($en), array_keys($fi))), "Missing from fi/{$file}.php");
            $this->assertSame([], array_values(array_diff(array_keys($fi), array_keys($en))), "Missing from en/{$file}.php");

            foreach ($en as $key => $value) {
                preg_match_all('/:[a-z_]+/', $value, $enParams);
                preg_match_all('/:[a-z_]+/', $fi[$key], $fiParams);
                $this->assertEqualsCanonicalizing(array_unique($enParams[0]), array_unique($fiParams[0]), "Placeholders differ in {$file}.{$key}");
            }
        }
    }

    public function test_every_built_in_validation_message_is_translated_to_finnish(): void
    {
        $builtIn = $this->flatten(require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php'));
        $fi = $this->flatten(require lang_path('fi/validation.php'));
        $builtIn = array_filter($builtIn, fn ($key) => ! str_starts_with($key, 'custom.'), ARRAY_FILTER_USE_KEY);

        $this->assertSame([], array_values(array_diff(array_keys($builtIn), array_keys($fi))));
        $this->assertTrue(Lang::has('validation.required', 'fi'));
    }

    public function test_every_translation_key_used_in_the_code_exists(): void
    {
        $missing = [];
        $files = [
            ...glob(app_path('{,*/,*/*/,*/*/*/}*.php'), GLOB_BRACE) ?: [],
            ...glob(resource_path('views/{,*/,*/*/}*.blade.php'), GLOB_BRACE) ?: [],
        ];
        $this->assertGreaterThan(50, count($files));

        foreach ($files as $file) {
            preg_match_all("/(?:__|trans_choice)\\('([a-z_]+\\.[a-z0-9_.]*[a-z0-9_])'/", (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $key) {
                foreach (['fi', 'en'] as $locale) {
                    if (! Lang::hasForLocale($key, $locale)) {
                        $missing[] = "{$locale}: {$key}";
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)));
    }

    /** @return array<string, string> */
    private function flatten(array $translations, string $prefix = ''): array
    {
        $flat = [];
        foreach ($translations as $key => $value) {
            if (is_array($value)) {
                $flat += $this->flatten($value, "{$prefix}{$key}.");
            } else {
                $flat["{$prefix}{$key}"] = (string) $value;
            }
        }

        return $flat;
    }
}
