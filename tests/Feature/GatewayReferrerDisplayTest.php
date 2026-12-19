<?php

namespace Tests\Feature;

use App\Models\GatewaySale;
use App\Models\ReferralCode;
use App\Models\ReferralShareMember;
use App\Models\RepresentativeReferral;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Models\OrganizationNode;
use App\Services\Organization\OrganizationTreeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Real-world scenarios for the referrer column + parties tree on gateway sales.
 */
class GatewayReferrerDisplayTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-webhook-secret';

    private User $referrer;

    private string $superToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['finopal.webhook_secret' => self::SECRET]);

        $this->referrer = User::query()->where('mobile', '09125555555')->firstOrFail();
        ReferralCode::query()->updateOrCreate(
            ['code' => 'REF-TREE-1'],
            ['user_id' => $this->referrer->id, 'source' => 'finopal', 'is_active' => true],
        );

        $super = User::query()->where('mobile', '09120000000')->firstOrFail();
        [, $this->superToken] = $super->createApiToken(Role::query()->where('slug', 'superuser')->value('id'));
    }

    /** Scenario 1: user signs up on Finopal with a referral code, then registers a gateway. */
    public function test_finopal_signup_with_referral_shows_referrer_in_list_detail_and_tree_data(): void
    {
        $this->signup('کاربر معرفی‌شده', '09130000001', '1110000001');
        $saleId = $this->gateway('09130000001', '1110000001', 'fp-tree-1', 'MRC-TREE-1');

        $list = $this->withToken($this->superToken)
            ->getJson('/api/gateway-sales?search=MRC-TREE-1')
            ->assertOk();
        $row = collect($list->json('data'))->firstWhere('id', $saleId);
        $this->assertNotNull($row, 'sale must appear in superuser list');

        $this->assertSame([$this->referrer->id], collect($row['referrers'])->pluck('user_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame($this->referrer->name, $row['referrers'][0]['user']['name']);
        $this->assertEquals(100, (float) $row['referrers'][0]['share_percent']);

        $rep = $row['representatives'][0];
        $this->assertSame('کاربر معرفی‌شده', $rep['user']['name']);
        $this->assertCount(1, $rep['referred_by']);
        $this->assertSame($this->referrer->id, $rep['referred_by'][0]['user_id']);
        $this->assertSame($this->referrer->name, $rep['referred_by'][0]['name']);

        $slugs = collect($row['managers'])->pluck('role.slug')->sort()->values()->all();
        $this->assertSame(['development_manager', 'sales_manager', 'senior_manager'], $slugs);

        $detail = $this->withToken($this->superToken)->getJson("/api/gateway-sales/{$saleId}")->assertOk();
        $this->assertSame($this->referrer->id, $detail->json('representatives.0.referred_by.0.user_id'));
        $this->assertSame($this->referrer->id, (int) $detail->json('referrers.0.user_id'));
        $this->assertEquals(2, (float) $row['referrer_rate_percent']);
        $this->assertEquals(2, (float) $detail->json('referrer_rate_percent'));
    }

    /** Scenario 2: representative with no referral record (e.g. placed manually) has no referrer. */
    public function test_direct_representative_without_referral_has_empty_referrer(): void
    {
        $user = $this->directRepresentative('نماینده بدون معرف', '09130000002', '1110000002');
        $this->assertFalse(RepresentativeReferral::query()->where('referred_user_id', $user->id)->exists());

        $saleId = $this->gateway('09130000002', '1110000002', 'fp-tree-2', 'MRC-TREE-2');

        $row = $this->withToken($this->superToken)->getJson("/api/gateway-sales/{$saleId}")->assertOk()->json();
        $this->assertSame([], $row['referrers']);
        $this->assertSame([], $row['representatives'][0]['referred_by']);
    }

    /** Scenario 3: split referral (shared referral link 60/40) → two referrers with their shares. */
    public function test_split_referral_shows_both_referrers_with_shares(): void
    {
        $other = User::query()->where('mobile', '09124444444')->firstOrFail();
        $user = $this->directRepresentative('نماینده لینک اشتراکی', '09130000003', '1110000003');
        $referral = RepresentativeReferral::query()->create([
            'referred_user_id' => $user->id,
            'referrer_user_id' => $this->referrer->id,
            'source' => 'shared_link',
        ]);
        ReferralShareMember::query()->create(['referral_id' => $referral->id, 'user_id' => $this->referrer->id, 'share_percent' => 60, 'approved_at' => now()]);
        ReferralShareMember::query()->create(['referral_id' => $referral->id, 'user_id' => $other->id, 'share_percent' => 40, 'approved_at' => now()]);

        $saleId = $this->gateway('09130000003', '1110000003', 'fp-tree-3', 'MRC-TREE-3');
        $row = $this->withToken($this->superToken)->getJson("/api/gateway-sales/{$saleId}")->assertOk()->json();

        $stored = collect($row['referrers'])->mapWithKeys(fn ($r) => [(int) $r['user_id'] => (float) $r['share_percent']]);
        $this->assertEquals($this->sortByKey([$this->referrer->id => 60.0, $other->id => 40.0]), $this->sortByKey($stored->all()));

        $perRep = collect($row['representatives'][0]['referred_by'])->mapWithKeys(fn ($r) => [$r['user_id'] => (float) $r['share_percent']]);
        $this->assertEquals($this->sortByKey([$this->referrer->id => 60.0, $other->id => 40.0]), $this->sortByKey($perRep->all()));
    }

    /** Scenario 4: superuser edits parties into a 50/50 shared sale → each rep keeps its own referrer. */
    public function test_multi_rep_parties_edit_keeps_per_rep_referrers(): void
    {
        $this->signup('نماینده الف', '09130000004', '1110000004');
        $saleId = $this->gateway('09130000004', '1110000004', 'fp-tree-4', 'MRC-TREE-4');
        $repA = User::query()->where('mobile', '09130000004')->firstOrFail();
        $repB = $this->directRepresentative('نماینده ب', '09130000005', '1110000005');

        $updated = $this->withToken($this->superToken)->postJson("/api/gateway-sales/{$saleId}/parties", [
            'representatives' => [
                ['user_id' => $repA->id, 'share_percent' => 50],
                ['user_id' => $repB->id, 'share_percent' => 50],
            ],
        ])->assertOk()->json();

        $reps = collect($updated['representatives'])->keyBy('user_id');
        $this->assertSame($this->referrer->id, $reps[$repA->id]['referred_by'][0]['user_id']);
        $this->assertSame([], $reps[$repB->id]['referred_by']);

        $this->assertCount(1, $updated['referrers']);
        $this->assertEquals(50, (float) $updated['referrers'][0]['share_percent'], 'referrer share follows rep A share');
        $this->assertSame('gateway', $updated['sale_kind']);
    }

    /** Scenario 5: search by referrer name/mobile finds the gateway. */
    public function test_search_by_referrer_finds_sale(): void
    {
        $this->signup('کاربر جستجو', '09130000006', '1110000006');
        $saleId = $this->gateway('09130000006', '1110000006', 'fp-tree-6', 'MRC-TREE-6');

        $ids = collect($this->withToken($this->superToken)
            ->getJson('/api/gateway-sales?per_page=100&search='.urlencode($this->referrer->mobile))
            ->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($saleId));
    }

    /** Scenario 6: the referrer can see the sale they introduced; an unrelated rep cannot. */
    public function test_referrer_can_view_and_outsider_cannot(): void
    {
        $this->signup('کاربر دسترسی', '09130000007', '1110000007');
        $saleId = $this->gateway('09130000007', '1110000007', 'fp-tree-7', 'MRC-TREE-7');

        [, $refToken] = $this->referrer->createApiToken(Role::query()->where('slug', 'representative')->value('id'));
        $this->withToken($refToken)->getJson("/api/gateway-sales/{$saleId}")->assertOk()
            ->assertJsonPath('representatives.0.referred_by.0.user_id', $this->referrer->id);
        $this->assertTrue(collect($this->withToken($refToken)->getJson('/api/gateway-sales?per_page=100')->json('data'))->pluck('id')->contains($saleId));

        $outsider = User::query()->where('mobile', '09129999999')->firstOrFail();
        [, $outToken] = $outsider->createApiToken(Role::query()->where('slug', 'representative')->value('id'));
        $this->withToken($outToken)->getJson("/api/gateway-sales/{$saleId}")->assertForbidden();
        $this->assertFalse(collect($this->withToken($outToken)->getJson('/api/gateway-sales?per_page=100')->json('data'))->pluck('id')->contains($saleId));
    }

    /** Scenario 7: repeated gateway webhook does not duplicate referrers. */
    public function test_duplicate_gateway_webhook_keeps_single_referrer_row(): void
    {
        $this->signup('کاربر تکراری', '09130000008', '1110000008');
        $saleId = $this->gateway('09130000008', '1110000008', 'fp-tree-8', 'MRC-TREE-8');
        $this->gateway('09130000008', '1110000008', 'fp-tree-8', 'MRC-TREE-8', expectCreated: false);

        $sale = GatewaySale::query()->withCount('referrers')->findOrFail($saleId);
        $this->assertSame(1, $sale->referrers_count);
        $this->assertSame(1, GatewaySale::query()->whereHas('gateway', fn ($q) => $q->where('merchant_code', 'MRC-TREE-8'))->count());
    }

    private function signup(string $name, string $mobile, string $nationalId): void
    {
        $this->postJson('/api/webhooks/finopal/signup', [
            'referral_code' => 'REF-TREE-1',
            'user' => ['name' => $name, 'mobile' => $mobile, 'national_id' => $nationalId],
        ], ['X-Finopal-Webhook-Secret' => self::SECRET])->assertOk()->assertJsonPath('user_created', true);
    }

    private function gateway(string $mobile, string $nationalId, string $externalId, string $merchant, bool $expectCreated = true): int
    {
        $res = $this->postJson('/api/webhooks/finopal/gateway', [
            'idempotency_key' => 'idem-'.$externalId,
            'user' => ['mobile' => $mobile, 'national_id' => $nationalId],
            'gateway' => ['external_id' => $externalId, 'merchant_code' => $merchant, 'name' => 'فروشگاه '.$externalId, 'amount' => 1000000],
        ], ['X-Finopal-Webhook-Secret' => self::SECRET])->assertOk()
            ->assertJsonPath('gateway_created', $expectCreated);

        return (int) $res->json('gateway_sale_id');
    }

    private function directRepresentative(string $name, string $mobile, string $nationalId): User
    {
        $user = User::factory()->create(['name' => $name, 'mobile' => $mobile, 'national_id' => $nationalId]);
        $repRole = Role::query()->where('slug', 'representative')->firstOrFail();
        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => $repRole->id,
            'effective_from' => now()->toDateString(),
            'is_primary' => true,
            'is_active' => true,
        ]);
        $parent = OrganizationNode::query()
            ->where('user_id', $this->referrer->id)
            ->where('is_active', true)
            ->firstOrFail()
            ->parent;
        app(OrganizationTreeService::class)->attach($user, $repRole, $parent, now()->toDateString());

        return $user;
    }

    /** @param array<int, float> $rows */
    private function sortByKey(array $rows): array
    {
        ksort($rows);

        return $rows;
    }
}
