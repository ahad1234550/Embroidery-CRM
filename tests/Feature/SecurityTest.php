<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    private function url(\Illuminate\Routing\Route $r): string
    {
        $user = (string) (User::query()->value('id') ?? 1);

        return '/'.ltrim(preg_replace(['/\{name\}/', '/\{user\}/', '/\{\w+\??\}/'], ['EmbroideryBackup_x.db', $user, '1'], $r->uri()), '/');
    }

    public function test_every_page_and_action_requires_signing_in(): void
    {
        $checked = 0;
        foreach (Route::getRoutes() as $r) {
            if (in_array($r->uri(), ['login', 'up'], true)) {
                continue;
            }
            foreach (array_diff($r->methods(), ['HEAD']) as $method) {
                $this->call($method, $this->url($r))->assertRedirect('/login');
                $checked++;
            }
        }
        $this->assertGreaterThan(45, $checked);
    }

    public function test_staff_cannot_use_any_administrator_page_or_action(): void
    {
        $this->flushSession();
        $this->actingAs($this->user(User::STAFF));
        $checked = 0;
        foreach (Route::getRoutes() as $r) {
            if (in_array('can:admin', $r->gatherMiddleware(), true)) {
                foreach (array_diff($r->methods(), ['HEAD']) as $method) {
                    $this->call($method, $this->url($r))->assertForbidden();
                    $checked++;
                }
            }
        }
        $this->assertGreaterThan(20, $checked);
        foreach (['dashboard', 'employees.index', 'lts.index', 'rates.index', 'slabs.index', 'daily', 'weekly', 'stock.index', 'reports', 'settings', 'account'] as $page) {
            $this->get(route($page))->assertOk()->assertDontSee(route('users.index'))->assertDontSee(route('backup'));
        }
    }

    public function test_sign_in_and_out(): void
    {
        $u = $this->user();
        $this->post('/login', ['email' => strtoupper($u->email), 'password' => 'correct-horse-1'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($u);
        $this->assertNotNull($u->fresh()->last_login_at);
        $this->get('/login')->assertRedirect('/');
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_failed_sign_in_gives_one_message_and_is_locked_after_five_attempts(): void
    {
        $u = $this->user();
        $same = 'The email address or password is not correct.';
        $inactive = $this->user(User::STAFF, ['is_active' => false]);
        $this->post('/login', ['email' => 'nobody@example.test', 'password' => 'x'])->assertSessionHasErrors(['email' => $same]);
        $this->post('/login', ['email' => $inactive->email, 'password' => 'correct-horse-1'])->assertSessionHasErrors(['email' => $same]);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $u->email, 'password' => 'wrong'])->assertSessionHasErrors(['email' => $same]);
        }
        $r = $this->post('/login', ['email' => $u->email, 'password' => 'correct-horse-1']);
        $this->assertStringContainsString('Too many failed attempts', $r->getSession()->get('errors')->first());
        $this->assertGuest();
        $this->assertNull(session()->getOldInput('password'));
    }

    public function test_one_account_is_protected_against_attempts_from_many_addresses(): void
    {
        $u = $this->user();
        for ($i = 0; $i < 50; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.$i.1"])->post('/login', ['email' => $u->email, 'password' => 'wrong']);
        }
        $r = $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])->post('/login', ['email' => $u->email, 'password' => 'correct-horse-1']);
        $this->assertStringContainsString('Too many failed attempts', $r->getSession()->get('errors')->first());
        // Changing the last half of an IPv6 address does not give new attempts.
        $v = $this->user();
        for ($i = 1; $i <= 6; $i++) {
            $r = $this->withServerVariables(['REMOTE_ADDR' => "2001:db8:1:1::$i"])->post('/login', ['email' => $v->email, 'password' => 'wrong']);
        }
        $this->assertStringContainsString('Too many failed attempts', $r->getSession()->get('errors')->first());
    }

    public function test_staff_reports_do_not_show_account_events_or_backups(): void
    {
        $this->actingAs($this->user());
        $this->post('/users', ['name' => 'Sara', 'email' => 'sara@example.test', 'role' => 'staff', 'password' => 'first-pass-123', 'password_confirmation' => 'first-pass-123']);
        $this->employee('Visible');
        $this->get('/reports?report=audit')->assertSee('Create user');
        $this->flushSession();
        $this->actingAs($this->user(User::STAFF));
        $this->get('/reports?report=audit')->assertSee('Visible')->assertDontSee('Create user')->assertDontSee('sara@example.test');
        $this->get('/reports/export?report=audit')->assertDontSee('sara@example.test');
        $this->get('/reports?report=backups')->assertDontSee('Backup &amp; Restore History', false)->assertDontSee('Backup history');
    }

    public function test_sign_out_question_is_readable(): void
    {
        $this->seedRules();
        $this->present($this->employee('Ahad'));
        $html = $this->actingAs($this->user())->get('/')->getContent();
        $this->assertStringContainsString('1 employee day(s) for today are still Draft', $html);
        $this->assertStringNotContainsString('&amp;#10;', $html);
    }

    public function test_deactivated_user_is_signed_out_immediately(): void
    {
        $u = $this->user(User::STAFF);
        $this->actingAs($u)->get('/')->assertOk();
        DB::table('users')->where('id', $u->id)->update(['is_active' => 0]);
        Auth::forgetGuards();
        $this->actingAs($u->fresh())->get('/')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_temporary_password_must_be_replaced_first(): void
    {
        $u = $this->user(User::STAFF, ['must_change_password' => true]);
        $this->actingAs($u)->get('/daily')->assertRedirect('/account');
        $form = ['email' => $u->email, 'current_password' => 'correct-horse-1'];
        $this->put('/account', $form)->assertSessionHasErrors('password');
        $this->put('/account', $form + ['password' => 'short1', 'password_confirmation' => 'short1'])->assertSessionHasErrors('password');
        $this->put('/account', $form + ['password' => 'correct-horse-1', 'password_confirmation' => 'correct-horse-1'])->assertSessionHasErrors('password');
        $this->put('/account', ['current_password' => 'wrong'] + $form + ['password' => 'new-password-22', 'password_confirmation' => 'new-password-22'])->assertSessionHasErrors('current_password');
        $this->put('/account', $form + ['password' => 'new-password-22', 'password_confirmation' => 'new-password-22'])->assertRedirect('/account')->assertSessionHasNoErrors();
        $this->get('/daily')->assertOk();
        $this->assertTrue(password_verify('new-password-22', $u->fresh()->password));
    }

    public function test_user_management_rules(): void
    {
        $admin = $this->user();
        $this->actingAs($admin);
        $new = ['name' => 'Sara', 'email' => 'Sara@Example.test', 'role' => 'staff', 'password' => 'first-pass-123', 'password_confirmation' => 'first-pass-123'];
        $this->post('/users', $new)->assertRedirect('/users');
        $sara = User::where('email', 'sara@example.test')->sole();
        $this->assertTrue($sara->must_change_password);
        $this->assertNotSame('first-pass-123', $sara->password);
        $this->post('/users', $new)->assertSessionHasErrors('email');
        $this->put("/users/{$admin->id}", ['name' => 'Me', 'email' => $admin->email, 'role' => 'staff', 'is_active' => 1])->assertSessionHasErrors();
        $this->put("/users/{$admin->id}", ['name' => 'Me', 'email' => $admin->email, 'role' => 'admin'])->assertSessionHasErrors();   // deactivating oneself
        $this->assertTrue($admin->fresh()->isAdmin() && $admin->fresh()->is_active);
        $this->assertSame('Create user', DB::table('audit_log')->orderByDesc('id')->value('action'));
        $this->assertStringNotContainsString('first-pass', (string) DB::table('audit_log')->orderByDesc('id')->value('details'));
        // Nobody can promote themselves through extra form fields.
        $this->actingAs($sara->fresh())->put('/account', ['name' => 'Owner', 'email' => 'sara@example.test', 'current_password' => 'first-pass-123',
            'password' => 'second-pass-1', 'password_confirmation' => 'second-pass-1', 'role' => 'admin']);
        $this->assertSame(['staff', 'Sara'], [$sara->fresh()->role, $sara->fresh()->name]);   // nor sign the audit log with another name
    }

    public function test_security_headers_on_every_response(): void
    {
        foreach ([$this->get('/login'), $this->get('/missing-page'), $this->actingAs($this->user())->get('/')] as $r) {
            $this->assertStringContainsString("script-src 'self'", $r->headers->get('Content-Security-Policy'));
            $this->assertSame('DENY', $r->headers->get('X-Frame-Options'));
            $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
            $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        }
        // The policy forbids inline scripts and styles, so no page may contain any.
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)|\sstyle=|\son\w+=/i', $this->get('/')->getContent());
    }

    public function test_typed_html_is_shown_as_text(): void
    {
        $this->actingAs($this->user());
        $x = '<script>alert(1)</script>';
        $this->seedRules();
        $id = $this->employee($x);
        $lt = $this->lts->save(null, 'LT"><img src=x>', $x, 100, 1000, true, $x);
        $this->daily->addEntry($this->present($id), $lt, 5, false);
        $stock = app(\App\Services\StockService::class);
        $item = $stock->saveItem(null, $x, true);
        $stock->addPurchases(self::MON, [[$item, 100, 100]]);
        $stock->addIssues(self::MON, [[$item, 50]]);
        foreach (['/', '/stock', '/stock/add', '/stock/give', '/stock/items', "/stock/items/$item/edit", '/stock/add?quantity_1='.urlencode($x), '/reports?report=stock', '/reports?report=weekly', '/employees', '/lts', "/lts/$lt/work", "/employees/$id/work", "/daily?employee=$id", "/weekly?employee=$id", '/reports?report=daily', '/reports?report=lt', '/reports?report=audit', '/employees?q='.urlencode($x)] as $page) {
            $html = $this->get($page)->assertOk()->getContent();
            $this->assertStringNotContainsString($x, $html, $page);
            $this->assertStringNotContainsString('<img src=x>', $html, $page);
        }
    }

    public function test_strange_input_never_breaks_a_page(): void
    {
        $this->actingAs($this->user());
        $this->seedRules();
        $this->employee('Ahad');
        $bad = ['%', "'", '"', '\\', '[]', '-1', '99999999999999999999', "a\0b", '2026-02-30', '0000-00-00', '9999-99-99'];
        foreach ($bad as $v) {
            $q = urlencode($v);
            foreach (["/?date=$q", "/employees?q=$q&page=$q", "/lts?q=$q", "/stock?date=$q", "/stock/items?q=$q&page=$q&inactive=$q", "/stock/add?date=$q&item_1=$q&quantity_1=$q&price_9=$q", "/stock/give?date=$q&item_1=$q", "/daily?date=$q&employee=$q&row=$q", "/weekly?date=$q&employee=$q", "/reports?report=$q&from=$q&to=$q&group=$q&employee=$q"] as $page) {
                $this->assertContains($this->get($page)->status(), [200], "$page");
            }
        }
        foreach (['/?date[]=1', '/daily?date[a]=1&employee[]=2', '/reports?report[]=x&from[]=1', '/employees?q[]=x', '/stock/items?q[]=x', '/stock/add?item_1[]=x&date[]=1'] as $page) {
            $this->assertSame(200, $this->get($page)->status(), $page);
        }
        $this->get('/reports?report=attendance&from=2026-12-08&to=2026-12-07')->assertOk()->assertSee('cannot be earlier');
        foreach (['../../.env', '..%2F..%2F.env', 'EmbroideryBackup_x.db', '.env'] as $name) {
            $this->assertSame(404, $this->get("/backup/files/$name")->status(), $name);
        }
        // The same for saving: a list where text is expected is an ordinary mistake, not a crash.
        foreach ([['post', '/employees', ['name' => ['x']]], ['post', '/lts', ['lt_number' => ['1'], 'total_pieces' => ['1']]], ['post', '/daily/attendance', ['date' => ['x'], 'status' => ['y']]],
            ['post', '/stitch-rates', ['name' => ['x'], 'min_stitches' => ['1']]], ['post', '/weekly/payments', ['amount' => ['1'], 'week' => ['x']]], ['post', '/settings/puffy', ['puffy' => ['1']]],
            ['post', '/stock/items', ['name' => ['x']]], ['post', '/stock/add', ['item_1' => ['1'], 'date' => ['x']]], ['post', '/stock/give', ['date' => self::MON, 'quantity_1' => ['1']]]] as [$method, $url, $data]) {
            $this->$method($url, $data)->assertRedirect()->assertSessionHasErrors();
        }
        $this->get('/employees/999999/edit')->assertNotFound();
        $this->get('/lts/99999999999999999999/edit')->assertNotFound();
    }

    public function test_administrator_command(): void
    {
        $this->artisan('embroidery:admin owner@example.test')->expectsQuestion('Full name', 'Owner')
            ->expectsQuestion('Password (at least 8 characters, with letters and numbers)', 'seven77')->assertFailed();
        $this->assertSame(0, User::count());
        $this->artisan('embroidery:admin Owner@Example.test')->expectsQuestion('Full name', 'Owner')
            ->expectsQuestion('Password (at least 8 characters, with letters and numbers)', 'eight888')
            ->expectsQuestion('Type the password again', 'eight888')->assertSuccessful();
        $this->post('/login', ['email' => 'owner@example.test', 'password' => 'eight888'])->assertRedirect(route('dashboard'));
        $this->assertTrue(User::sole()->isAdmin());
    }
}
