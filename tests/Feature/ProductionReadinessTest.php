<?php

namespace Tests\Feature;

use App\Mail\CorreoContacto;
use App\Models\Usuario;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Encryption\MissingAppKeyException;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Route;

class ProductionReadinessTest extends TestCase
{
    public function createApplication()
    {
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->instance('env', 'testing');

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.env' => 'testing',
            'app.key' => 'base64:' . base64_encode(str_repeat('t', 32)),
            'session.driver' => 'file',
            'session.secure' => false,
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
    }

    public function test_missing_key_reproduces_the_production_exception(): void
    {
        config(['app.key' => null]);
        $this->withoutExceptionHandling();
        $this->expectException(MissingAppKeyException::class);
        $this->get('/');
    }

    public function test_public_pages_work_without_database_tables(): void
    {
        $this->get('/')->assertOk()->assertSee('DaloWeb')->assertSee('name="_token"', false);
        $this->get('/login')->assertOk();
        $this->get('/admin')->assertRedirect('/login');
    }

    public function test_public_pages_offer_cookie_consent_and_the_policy_without_loading_google(): void
    {
        foreach (['/', '/precios', '/proyectos', '/privacidad', '/cookies'] as $path) {
            $response = $this->get($path)->assertOk()
                ->assertSee('id="cookieBanner"', false)
                ->assertSee('data-cookie-choice="accepted"', false)
                ->assertSee('data-cookie-choice="rejected"', false)
                ->assertSee('Cambiar cookies')
                ->assertSee(route('cookies'))
                ->assertDontSee('src="https://www.googletagmanager.com', false);
            $this->assertLessThan(
                strpos($response->getContent(), 'js/landing/analytics.js'),
                strpos($response->getContent(), 'js/landing/cookies.js')
            );
        }
        $this->get('/cookies')->assertSee('Política de cookies')->assertSee('G-TT318T6SZZ')
            ->assertSee('180 días')->assertSee(config('session.cookie'));
        $this->get('/login')->assertDontSee('js/landing/cookies.js', false);
    }

    public function test_contact_sends_mail_and_displays_server_confirmation(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test']);
        $this->post('/contacto', $this->contactData())
            ->assertRedirect(route('inicio') . '#contacto')
            ->assertSessionHas('success');
        Mail::assertSent(CorreoContacto::class, fn($mail) => $mail->hasTo('hola@daloweb.es') && $mail->email === 'cliente@example.test');
        $this->get('/')->assertSee('Mensaje enviado correctamente.');
    }

    public function test_contact_discards_submissions_that_fill_the_honeypot(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test']);
        $this->post('/contacto', $this->contactData() + ['website' => 'https://spam.example'])
            ->assertRedirect(route('inicio') . '#contacto')
            ->assertSessionHas('success');
        Mail::assertNothingSent();
    }

    public function test_contact_requires_and_verifies_turnstile_when_configured(): void
    {
        Mail::fake();
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'services.turnstile.site_key' => 'site-key',
            'services.turnstile.secret_key' => 'secret-key',
        ]);
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => true]),
        ]);
        $this->get('/')->assertSee('data-appearance="interaction-only"', false);

        $this->post('/contacto', $this->contactData())
            ->assertSessionHasErrors('cf-turnstile-response');
        Mail::assertNothingSent();

        $this->post('/contacto', $this->contactData() + ['cf-turnstile-response' => 'valid-token'])
            ->assertSessionHas('success');
        Http::assertSent(fn($request) => $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
            && $request['secret'] === 'secret-key'
            && $request['response'] === 'valid-token');
        Mail::assertSent(CorreoContacto::class);
    }

    public function test_contact_rejects_unsuccessful_turnstile_verification(): void
    {
        Mail::fake();
        config([
            'services.turnstile.site_key' => 'site-key',
            'services.turnstile.secret_key' => 'secret-key',
        ]);
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => false]),
        ]);

        $this->post('/contacto', $this->contactData() + ['cf-turnstile-response' => 'invalid-token'])
            ->assertSessionHas('error')->assertSessionMissing('success');
        Mail::assertNothingSent();
    }

    public function test_selected_pack_is_validated_and_included_in_the_contact_email(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test']);
        $this->post('/contacto', $this->contactData() + ['pack' => 'web-profesional'])
            ->assertSessionHas('success');
        Mail::assertSent(CorreoContacto::class, function ($mail) {
            return $mail->pack === 'web-profesional' && str_contains($mail->render(), 'Web Profesional');
        });
    }

    public function test_contact_rejects_unknown_packs_and_packs_for_another_service(): void
    {
        Mail::fake();
        foreach (['inventado', 'sistema-reservas'] as $pack) {
            $this->post('/contacto', $this->contactData() + ['pack' => $pack])
                ->assertSessionHasErrors('pack')->assertSessionMissing('success');
        }
        Mail::assertNothingSent();
    }

    public function test_contact_error_preserves_selected_pack_and_explains_invalid_fields(): void
    {
        Mail::fake();
        $this->post('/contacto', array_replace($this->contactData(), [
            'pack' => 'web-profesional',
            'email' => 'incorrecto',
        ]))->assertSessionHasErrors('email')->assertSessionHasInput('pack', 'web-profesional');
        $this->get('/')->assertOk()
            ->assertSee('value="web-profesional"', false)
            ->assertSee('id="email-error"', false)
            ->assertSee('aria-describedby="email-error"', false);
        Mail::assertNothingSent();
    }

    public function test_invalid_pack_array_does_not_break_the_redirected_contact_page(): void
    {
        Mail::fake();
        $this->post('/contacto', $this->contactData() + ['pack' => ['web-profesional']])
            ->assertSessionHasErrors('pack');
        $this->get('/')->assertOk();
        Mail::assertNothingSent();
    }

    public function test_sitemap_and_canonical_use_the_configured_public_domain(): void
    {
        config(['app.url' => 'https://www.daloweb.es']);
        $response = $this->get('/sitemap.xml')->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml);
        $this->assertCount(11, $xml->url);
        $this->assertSame('https://www.daloweb.es/', (string) $xml->url[0]->loc);
        foreach ($xml->url as $url) {
            $path = parse_url((string) $url->loc, PHP_URL_PATH);
            $this->get($path)->assertOk()->assertSee('rel="canonical" href="' . (string) $url->loc . '"', false);
        }
        $this->get('/')->assertSee('rel="canonical" href="https://www.daloweb.es/"', false);
        $this->get('/login')->assertSee('name="robots" content="noindex"', false);
    }

    public function test_service_pages_have_distinct_metadata_and_matching_breadcrumbs(): void
    {
        config(['app.url' => 'https://www.daloweb.es']);
        $titles = [];
        foreach (config('servicios') as $slug => $servicio) {
            $response = $this->get('/' . $slug)->assertOk()
                ->assertSee($servicio['h1'])->assertSee('type="application/ld+json"', false);
            $content = $response->getContent();
            preg_match('/<title>(.*?)<\/title>/s', $content, $title);
            $titles[] = $title[1];
            preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $content, $json);
            $schema = json_decode($json[1], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('Organization', $schema['@graph'][0]['@type']);
            $crumbs = $schema['@graph'][1]['itemListElement'];
            $this->assertSame($servicio['nombre'], $crumbs[1]['name']);
            $this->assertSame('https://www.daloweb.es/' . $slug, $crumbs[1]['item']);
            $this->assertStringNotContainsString('languages.js', $content);
        }
        $this->assertCount(4, array_unique($titles));
    }

    public function test_robots_and_sitemap_follow_the_same_domain_and_real_guide_dates(): void
    {
        config(['app.url' => 'https://canonical.example.test']);
        $this->get('/robots.txt')->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('Sitemap: https://canonical.example.test/sitemap.xml', false)
            ->assertSee('Disallow: /admin', false)
            ->assertDontSee('Disallow: /login', false)
            ->assertDontSee('Disallow: /demo', false);
        $xml = simplexml_load_string($this->get('/sitemap.xml')->assertOk()->getContent());
        $locations = [];
        foreach ($xml->url as $url) {
            $locations[] = (string) $url->loc;
            $path = parse_url((string) $url->loc, PHP_URL_PATH);
            if (str_starts_with($path, '/guias/')) {
                $this->assertSame(config('guias')[substr($path, 7)]['actualizado'], (string) $url->lastmod);
            } else {
                $this->assertFalse(isset($url->lastmod));
            }
        }
        $this->assertCount(count(array_unique($locations)), $locations);
        foreach (['/login', '/admin', '/demo', '/privacidad', '/aviso-legal', '/cookies'] as $path) {
            $this->assertNotContains('https://canonical.example.test' . $path, $locations);
        }
    }

    public function test_search_verification_metadata_and_service_schema_are_available(): void
    {
        config(['seo.google_verification' => 'google-test-code', 'seo.bing_verification' => 'bing-test-code']);
        $response = $this->get('/diseno-web')->assertOk()
            ->assertSee('name="google-site-verification" content="google-test-code"', false)
            ->assertSee('name="msvalidate.01" content="bing-test-code"', false)
            ->assertSee('index, follow, max-image-preview:large', false);
        preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $response->getContent(), $json);
        $graph = json_decode($json[1], true, 512, JSON_THROW_ON_ERROR)['@graph'];
        $nodes = array_column($graph, null, '@type');
        $this->assertSame('DaloWeb', $nodes['WebSite']['name']);
        $this->assertSame('Diseño web', $nodes['Service']['name']);
        $this->assertSame($nodes['Organization']['@id'], $nodes['Service']['provider']['@id']);
        $this->get('/')->assertDontSee('privacy_form_summary', false)
            ->assertDontSee('Responsable:')->assertSee('Diseño web, apps y software a medida | DaloWeb');
        $slug = array_key_first(config('guias'));
        $this->get('/guias/' . $slug)->assertSee('property="og:type" content="article"', false);
        config(['seo.google_verification' => null, 'seo.bing_verification' => null]);
        $this->get('/')->assertDontSee('name="google-site-verification"', false)
            ->assertDontSee('name="msvalidate.01"', false);
        $this->get('/privacidad')->assertSee('noindex, follow', false);
    }

    public function test_external_service_pack_link_preselects_contact_without_javascript(): void
    {
        $this->get('/?pack=sistema-reservas')->assertOk()
            ->assertSee('value="sistema-reservas"', false)
            ->assertSee('value="reservas" selected', false);
        $this->get('/?tipo=medida')->assertOk()->assertSee('value="medida" selected', false);
        foreach (['/?pack=inventado', '/?pack[]=web-profesional', '/?tipo[]=web'] as $path) {
            $this->get($path)->assertOk();
        }
    }

    public function test_public_portfolio_and_price_page_preserve_existing_offer(): void
    {
        $this->get('/proyectos')->assertOk()->assertSee('Budgetix')->assertSee('Fuerza Neta');
        $this->get('/precios')->assertOk()->assertSee('200 €')->assertSee('600 €')->assertSee('800 €')
            ->assertSee('Impuestos')->assertSee('mantenimiento continuado');
    }

    public function test_guides_have_article_metadata_and_three_level_breadcrumbs(): void
    {
        config(['app.url' => 'https://www.daloweb.es']);
        $this->get('/guias')->assertOk()->assertSee('Guías para preparar tu proyecto');
        foreach (config('guias') as $slug => $guia) {
            $response = $this->get('/guias/' . $slug)->assertOk()->assertSee($guia['h1']);
            preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $response->getContent(), $json);
            $schema = json_decode($json[1], true, 512, JSON_THROW_ON_ERROR);
            $this->assertCount(3, $schema['@graph'][1]['itemListElement']);
            $this->assertSame('https://www.daloweb.es/guias', $schema['@graph'][1]['itemListElement'][1]['item']);
            $this->assertSame('Article', $schema['@graph'][2]['@type']);
            $this->assertSame($guia['actualizado'], $schema['@graph'][2]['dateModified']);
        }
        $this->get('/guias/no-existe')->assertNotFound();
    }

    public function test_confirmed_contact_event_contains_no_personal_fields_and_is_flushed(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test']);
        $this->post('/contacto', $this->contactData() + ['pack' => 'web-profesional'])
            ->assertSessionHas('contact_event', function ($event) {
                return $event['event'] === 'lead_submit_success'
                    && $event['pack'] === 'web-profesional'
                    && array_keys($event) === ['event', 'service', 'pack', 'id', 'origin']
                    && $event['origin'] === 'directo';
            });
        $response = $this->get('/')->assertSee('id="contactEvent"', false);
        preg_match('/<script type="application\/json" id="contactEvent">(.*?)<\/script>/s', $response->getContent(), $json);
        $payload = json_decode($json[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('lead_submit_success', $payload['event']);
        $this->assertStringNotContainsString('cliente@example.test', $json[1]);
        $this->assertStringNotContainsString('Necesito una página web', $json[1]);
        $this->get('/')->assertDontSee('id="contactEvent"', false);
    }

    public function test_failed_delivery_emits_error_event_instead_of_conversion(): void
    {
        Mail::fake();
        config(['mail.default' => 'log']);
        $this->post('/contacto', $this->contactData())
            ->assertSessionHas('contact_event', ['event' => 'lead_submit_error', 'reason' => 'delivery'])
            ->assertSessionMissing('success');
        Mail::assertNothingSent();
    }

    public function test_demo_noindex_does_not_remove_private_access_protection(): void
    {
        Schema::create('demos', function ($table) {
            $table->id();
            $table->string('slug');
            $table->boolean('activa');
            $table->string('visibilidad');
        });
        \App\Models\Demo::insert([
            ['slug' => 'publica', 'activa' => true, 'visibilidad' => 'publica'],
            ['slug' => 'privada', 'activa' => true, 'visibilidad' => 'privada'],
        ]);
        Route::get('/seo-demo-check/{slug}', fn() => response('demo'))
            ->middleware(\App\Http\Middleware\AccesoDemo::class);
        $this->get('/seo-demo-check/publica')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
        $this->get('/seo-demo-check/privada')->assertNotFound();
    }

    public function test_log_mailer_does_not_report_false_success(): void
    {
        Mail::fake();
        config(['mail.default' => 'log']);
        $this->post('/contacto', $this->contactData())
            ->assertSessionHas('error')->assertSessionMissing('success')
            ->assertSessionHasInput('nombre', 'Cliente');
        Mail::assertNothingSent();
    }

    public function test_smtp_failure_preserves_the_message_and_displays_error(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test']);
        Mail::shouldReceive('to')->once()->with('hola@daloweb.es')->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('SMTP unavailable'));
        $this->post('/contacto', $this->contactData())
            ->assertSessionHas('error')->assertSessionMissing('success')
            ->assertSessionHasInput('mensaje', 'Necesito una página web.');
        $this->get('/')->assertSee('Error al enviar el mensaje.');
    }

    public function test_contact_validation_and_throttling(): void
    {
        Mail::fake();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/contacto', [])->assertSessionHasErrors(['nombre', 'email', 'tipo', 'mensaje']);
        }
        $this->post('/contacto', [])->assertStatus(429);
        Mail::assertNothingSent();
    }

    public function test_login_rehashes_the_spanish_password_column(): void
    {
        Schema::create('usuarios', function ($table) {
            $table->id();
            $table->string('nombre');
            $table->string('correo')->unique();
            $table->string('contrasena');
            $table->string('rol');
            $table->timestamp('creado_en')->nullable();
            $table->timestamp('actualizado_en')->nullable();
        });
        $oldHash = Hash::make('test-password', ['rounds' => 4]);
        $user = Usuario::create([
            'nombre' => 'Admin',
            'correo' => 'admin@example.test',
            'contrasena' => $oldHash,
            'rol' => 'admin',
        ]);
        $this->assertTrue(Auth::attempt(['correo' => $user->correo, 'password' => 'test-password']));
        $this->assertNotSame($oldHash, $user->fresh()->contrasena);
        $this->assertTrue(Hash::check('test-password', $user->fresh()->contrasena));
    }

    public function test_production_check_rejects_missing_key_and_tables(): void
    {
        config(['app.key' => null]);
        $this->artisan('app:check-production')
            ->expectsOutputToContain('APP_KEY ausente o inválida')
            ->expectsOutputToContain('Tabla usuarios disponible')
            ->assertExitCode(1);
    }

    public function test_production_check_accepts_complete_configuration(): void
    {
        $this->app->instance('env', 'production');
        config([
            'app.url' => 'https://www.daloweb.es',
            'app.debug' => false,
            'session.secure' => true,
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
        ]);
        foreach (['usuarios', 'tareas', 'comentarios_tareas', 'gastos', 'ingresos', 'demos', 'personal_access_tokens'] as $table) {
            Schema::create($table, fn($blueprint) => $blueprint->id());
        }
        $this->artisan('app:check-production')->assertSuccessful();
    }

    private function contactData(): array
    {
        return ['nombre' => 'Cliente', 'email' => 'cliente@example.test', 'tipo' => 'web', 'mensaje' => 'Necesito una página web.'];
    }
}
