<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Models\Group;
use App\Models\License;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Only an active, unexpired license provides seats. */
class SeatLicenseTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->manager = User::factory()->create(['tier' => 'team', 'permissions' => Permission::team() | Permission::teamManagerMask()]);
        Group::createForOwner($this->manager);
    }

    private function license(int $seats, ?\DateTimeInterface $expiresAt = null, string $status = 'active'): License
    {
        return License::create([
            'user_id'        => $this->manager->id,
            'lemon_key_hash' => hash('sha256', Str::uuid()->toString()),
            'status'         => $status,
            'tier'           => 'team',
            'seats'          => $seats,
            'expires_at'     => $expiresAt,
        ]);
    }

    private function invite()
    {
        return $this->actingAs($this->manager->fresh())->post('/console/admin/members', ['email' => 'new@example.com']);
    }

    public static function usableExpiries(): array
    {
        return ['open ended' => [null], 'future' => ['+1 day']];
    }

    #[DataProvider('usableExpiries')]
    public function test_a_current_license_seats_an_invite(?string $expiry): void
    {
        $this->license(5, $expiry === null ? null : now()->modify($expiry));

        $this->invite()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', ['email' => 'new@example.com']);
    }

    public static function unusableLicenses(): array
    {
        return [
            'expired'      => ['-1 day', 'active'],
            'expires now'  => ['+0 seconds', 'active'],
            'cancelled'    => ['+1 day', 'cancelled'],
            'paused'       => ['+1 day', 'paused'],
        ];
    }

    #[DataProvider('unusableLicenses')]
    public function test_a_license_that_is_not_current_seats_nobody(string $expiry, string $status): void
    {
        $this->freezeSecond();
        $this->license(5, now()->modify($expiry), $status);

        $this->invite()->assertSessionHasErrors('email');

        $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);
    }

    public function test_an_expired_larger_license_does_not_raise_the_seat_limit(): void
    {
        $this->license(5, now()->subDay());
        $this->license(1);

        $this->invite()->assertSessionHasErrors('email');
    }

    public function test_members_page_shows_the_current_seat_total(): void
    {
        $this->license(5, now()->subDay());
        $this->license(2);

        $this->actingAs($this->manager->fresh())->get('/console/admin/members')
            ->assertInertia(fn ($page) => $page->where('seats_total', 2));
    }

    public function test_seats_page_shows_no_license_once_expired(): void
    {
        $this->license(5, now()->subDay());

        $this->actingAs($this->manager->fresh())->get('/console/admin/seats')
            ->assertInertia(fn ($page) => $page->where('license', null));
    }

    public function test_seats_page_shows_the_license_that_sets_the_limit(): void
    {
        $this->license(5);
        $this->travel(1)->minutes();
        $this->license(1);

        $this->actingAs($this->manager->fresh())->get('/console/admin/seats')
            ->assertInertia(fn ($page) => $page->where('license.seats', 5));
    }
}
