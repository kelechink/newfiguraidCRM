<?php

namespace Tests\Feature;

use App\Models\KnownDevice;
use App\Models\LoginEvent;
use App\Models\User;
use App\Notifications\Alert;
use App\Support\ColumnCache;
use Database\Seeders\CoreSeeder;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Sign-in must not show a 500 when the mail server or the database's information_schema misbehave. */
class LoginResilienceTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        $this->seed([CoreSeeder::class, \Database\Seeders\DemoSeeder::class]);

        return User::where("email", "admin@figuraid.test")->firstOrFail();
    }

    public function test_alert_emails_are_queued_and_the_in_app_notice_is_immediate(): void
    {
        $a = new Alert('x', 'y', null, true);
        $this->assertInstanceOf(ShouldQueue::class, $a);
        $this->assertSame('sync', $a->viaConnections()['database']);
    }

    public function test_new_device_sign_in_survives_a_broken_mail_server(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'queue.default' => 'database']);
        $u = $this->user();
        $u->forceFill(['quiet_hours' => null])->save();
        KnownDevice::create(['user_id' => $u->id, 'fingerprint' => 'another-browser']);

        event(new Login('web', $u, false));

        $this->assertSame(1, LoginEvent::where('user_id', $u->id)->where('event', 'success')->count());
        $this->assertSame(1, $u->notifications()->count());
    }

    public function test_cached_column_list_is_used_for_mass_assignment(): void
    {
        $cols = Schema::getColumnListing('login_events');
        ColumnCache::install(['login_events' => array_values(array_diff($cols, ['user_agent']))]);
        $e = (new LoginEvent)->fill(['email' => 'a@b.c', 'user_agent' => 'dropped']);
        ColumnCache::install(['login_events' => $cols]);
        $this->assertSame('a@b.c', $e->email);
        $this->assertNull($e->user_agent);
    }
}
