<?php

namespace Tests\Feature\Checkouts\Ui;

use App\Mail\CheckoutConsumableMail;
use App\Models\Actionlog;
use App\Models\CheckoutAcceptance;
use App\Models\Company;
use App\Models\Consumable;
use App\Models\ConsumableAssignment;
use App\Models\Deal;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ConsumableCheckoutTest extends TestCase
{
    public function test_web_checkout_can_be_returned_per_unit_without_double_counting_stock(): void
    {
        $actor = User::factory()->superuser()->create();
        $recipient = User::factory()->create();
        $consumable = Consumable::factory()->requiringAcceptance()->create([
            'qty' => 10,
            'auto_consume_on_checkout' => false,
        ]);
        $this->actingAs($actor);
        $this->assertTrue($consumable->checkOut(User::factory()->create(), 2));
        $ledgerQuantity = $consumable->locationAssignments()->sum('quantity');

        $this->post(route('consumables.checkout.store', $consumable), [
            'assigned_user' => $recipient->id,
            'checkout_qty' => 3,
        ])->assertSessionHas('success');

        $this->assertSame(5, $consumable->fresh()->numRemaining());
        [$returned, $consumed, $outstanding] = $consumable->outstandingAssignments()->orderBy('id')->get()->all();
        $olderAcceptance = CheckoutAcceptance::where('checkoutable_id', $consumable->id)
            ->where('checkoutable_type', Consumable::class)->where('assigned_to_id', $recipient->id)->firstOrFail();
        $this->assertEquals(3, $olderAcceptance->qty);

        $this->post(route('consumables.consume', [$consumable, $consumed]))->assertSessionHas('success');
        $this->assertSame(5, $consumable->fresh()->numRemaining());

        $returnUrl = route('consumables.return', [$consumable, $returned]);
        $this->post($returnUrl)->assertRedirect(route('consumables.show', $consumable))->assertSessionHas('success');
        $this->post($returnUrl)->assertNotFound();
        $this->post(route('consumables.return', [$consumable, $consumed]))->assertSessionHas('error');

        $fresh = $consumable->fresh();
        $this->assertSame(6, $fresh->numRemaining());
        $this->assertSame(4, $fresh->numCheckedOut());
        $this->assertSame(3, $fresh->numOutstanding());
        $this->assertSame(1, $fresh->numConsumed());
        $this->assertSame($ledgerQuantity, $fresh->locationAssignments()->sum('quantity'));
        $this->assertNotNull($consumed->fresh()->consumed_at);
        $this->assertNull($outstanding->fresh()->consumed_at);
        $this->assertModelMissing($returned);
        $this->assertEquals(2, $olderAcceptance->fresh()->qty);
        $this->assertSame(1, Actionlog::query()->where([
            'item_type' => Consumable::class,
            'item_id' => $consumable->id,
            'action_type' => 'checkin from',
            'created_by' => $actor->id,
            'target_id' => $recipient->id,
            'quantity' => 1,
        ])->count());

        $this->get(route('consumables.show', $consumable))
            ->assertOk()
            ->assertSee('CONSUMABLE_ID', false)
            ->assertSee('Return to stock', false);

        $this->actingAsForApi($actor)->getJson(route('api.consumables.index'))
            ->assertOk()
            ->assertJsonPath('rows.0.remaining', 6)
            ->assertJsonPath('rows.0.checked_out', 4)
            ->assertJsonPath('rows.0.consumed', 1);
    }

    public function test_return_requires_checkout_permission_and_the_matching_consumable(): void
    {
        $consumable = Consumable::factory()->checkedOutToUser()->create();
        $assignment = $consumable->outstandingAssignments()->firstOrFail();
        $other = Consumable::factory()->create();

        $this->actingAs(User::factory()->viewConsumables()->create())
            ->post(route('consumables.return', [$consumable, $assignment]))
            ->assertForbidden();

        $this->actingAs(User::factory()->superuser()->create())
            ->post(route('consumables.return', [$other, $assignment]))
            ->assertNotFound();

        $this->assertModelExists($assignment);
    }

    public function test_checkout_to_deal_records_sale_and_prevents_over_allocation(): void
    {
        $consumable = Consumable::factory()->create(['qty' => 5]);
        $deal = Deal::create(['name' => 'Consumable sale']);
        $actor = User::factory()->checkoutConsumables()->create();
        $payload = [
            'checkout_to_type' => 'deal',
            'assigned_deal' => $deal->id,
            'checkout_qty' => 2,
            'note' => 'Sold for installation',
            'redirect_option' => 'target',
        ];

        $this->actingAs($actor)
            ->post(route('consumables.checkout.store', $consumable), $payload)
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('error')
            ->assertRedirect(route('deals.show', $deal));

        $this->assertDatabaseHas('consumables_locations', [
            'consumable_id' => $consumable->id,
            'assigned_to' => $deal->id,
            'assigned_type' => Deal::class,
            'type' => ConsumableAssignment::SOLD,
            'quantity' => 2,
        ]);
        $saleLogs = Actionlog::where([
            'action_type' => 'sell',
            'item_type' => Consumable::class,
            'item_id' => $consumable->id,
            'target_type' => Deal::class,
            'target_id' => $deal->id,
            'created_by' => $actor->id,
            'note' => 'Sold for installation',
        ]);
        $this->assertSame(1, $saleLogs->count());
        $this->assertEquals(3, $consumable->fresh()->numRemaining());

        $this->post(route('consumables.checkout.store', $consumable), array_replace($payload, ['checkout_qty' => 4]))
            ->assertSessionHas('error');
        $this->assertSame(1, $saleLogs->count());
        $this->assertEquals(3, $consumable->fresh()->numRemaining());
    }

    public function test_checking_out_consumable_requires_correct_permission()
    {
        $this->actingAs(User::factory()->create())
            ->post(route('consumables.checkout.store', Consumable::factory()->create()))
            ->assertForbidden();
    }

    public function test_page_renders()
    {
        $this->actingAs(User::factory()->superuser()->create())
            ->get(route('consumables.checkout.show', Consumable::factory()->create()->id))
            ->assertOk();
    }

    public function test_validation_when_checking_out_consumable()
    {
        $this->actingAs(User::factory()->checkoutConsumables()->create())
            ->post(route('consumables.checkout.store', Consumable::factory()->create()), [
                // missing assigned_user
            ])
            ->assertSessionHasErrors('assigned_user');
    }

    public function test_consumable_must_be_available_when_checking_out()
    {
        $this->actingAs(User::factory()->checkoutConsumables()->create())
            ->post(route('consumables.checkout.store', Consumable::factory()->withoutItemsRemaining()->create()), [
                'assigned_user' => User::factory()->create()->id,
            ])
            ->assertSessionHas('error');
    }

    public function test_consumable_can_be_checked_out()
    {
        $consumable = Consumable::factory()->create();
        $user = User::factory()->create();

        $this->actingAs(User::factory()->checkoutConsumables()->create())
            ->post(route('consumables.checkout.store', $consumable), [
                'assigned_user' => $user->id,
            ]);

        $this->assertDatabaseHas('consumables_users', [
            'consumable_id' => $consumable->id,
            'assigned_to' => $user->id,
        ]);
        $this->assertHasTheseActionLogs($consumable, ['create', 'checkout']);
    }

    public function test_user_sent_notification_upon_checkout()
    {
        Mail::fake();

        $consumable = Consumable::factory()->create();
        $user = User::factory()->create();

        $this->actingAs(User::factory()->checkoutConsumables()->create())
            ->post(route('consumables.checkout.store', $consumable), [
                'assigned_user' => $user->id,
            ]);

        Mail::assertSent(CheckoutConsumableMail::class, function ($mail) use ($user) {
            return $mail->hasTo($user->email);
        });
    }

    public function test_action_log_created_upon_checkout()
    {
        $consumable = Consumable::factory()->create();
        $actor = User::factory()->checkoutConsumables()->create();
        $user = User::factory()->create();

        $this->actingAs($actor)
            ->post(route('consumables.checkout.store', $consumable), [
                'assigned_user' => $user->id,
                'note' => 'oh hi there',
            ]);

        $this->assertEquals(
            1,
            Actionlog::where([
                'action_type' => 'checkout',
                'target_id' => $user->id,
                'target_type' => User::class,
                'item_id' => $consumable->id,
                'item_type' => Consumable::class,
                'created_by' => $actor->id,
                'note' => 'oh hi there',
            ])->count(),
            'Log entry either does not exist or there are more than expected'
        );
    }

    public function test_consumable_checkout_page_post_is_redirected_if_redirect_selection_is_index()
    {
        $consumable = Consumable::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->from(route('consumables.index'))
            ->post(route('consumables.checkout.store', $consumable), [
                'assigned_user' => User::factory()->create()->id,
                'redirect_option' => 'index',
                'assigned_qty' => 1,
            ])
            ->assertStatus(302)
            ->assertRedirect(route('consumables.index'));
    }

    public function test_consumable_checkout_page_post_is_redirected_if_redirect_selection_is_item()
    {
        $consumable = Consumable::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->from(route('consumables.index'))
            ->post(route('consumables.checkout.store', $consumable), [
                'assigned_user' => User::factory()->create()->id,
                'redirect_option' => 'item',
                'assigned_qty' => 1,
            ])
            ->assertStatus(302)
            ->assertRedirect(route('consumables.show', $consumable));
    }

    public function test_consumable_checkout_page_post_is_redirected_if_redirect_selection_is_target()
    {
        $user = User::factory()->create();
        $consumable = Consumable::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->from(route('components.index'))
            ->post(route('consumables.checkout.store', $consumable), [
                'assigned_user' => $user->id,
                'redirect_option' => 'target',
                'assigned_qty' => 1,
            ])
            ->assertStatus(302)
            ->assertRedirect(route('users.show', $user));
    }

    public function test_quantity_stored_in_action_log()
    {
        $consumable = Consumable::factory()->create(['qty' => 3]);
        $user = User::factory()->create();

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->from(route('components.index'))
            ->post(route('consumables.checkout.store', $consumable), [
                'assigned_to' => $user->id,
                'redirect_option' => 'target',
                'checkout_qty' => 2,
            ]);

        $this->assertDatabaseHas('action_logs', [
            'action_type' => 'checkout',
            'target_id' => $user->id,
            'target_type' => User::class,
            'item_id' => $consumable->id,
            'item_type' => Consumable::class,
            'quantity' => 2,
            'created_by' => $admin->id,
        ]);
    }

    public function test_consumable_checkout_page_post_redirects_to_signature_page_when_sign_in_place_is_checked()
    {
        $targetUser = User::factory()->create();
        $consumable = Consumable::factory()->requiringAcceptance()->create();

        $response = $this->actingAs(User::factory()->admin()->create())
            ->from(route('consumables.checkout.show', $consumable))
            ->post(route('consumables.checkout.store', $consumable), [
                'assigned_to' => $targetUser->id,
                'redirect_option' => 'index',
                'checkout_qty' => 2,
                'sign_in_place' => 1,
            ]);

        $acceptance = CheckoutAcceptance::query()
            ->where('checkoutable_type', Consumable::class)
            ->where('checkoutable_id', $consumable->id)
            ->where('assigned_to_id', $targetUser->id)
            ->pending()
            ->latest()
            ->first();

        $this->assertNotNull($acceptance);
        $this->assertEquals(2, $acceptance->qty);
        $this->assertDatabaseCount('checkout_acceptances', 1);

        $response->assertStatus(302)
            ->assertRedirect(route('account.accept.item', $acceptance));
    }

    public function test_consumable_sign_in_place_creates_acceptance_when_acceptance_not_required()
    {
        $targetUser = User::factory()->create();
        $consumable = Consumable::factory()->notRequiringAcceptance()->create(['qty' => 5]);

        $response = $this->actingAs(User::factory()->admin()->create())
            ->from(route('consumables.checkout.show', $consumable))
            ->post(route('consumables.checkout.store', $consumable), [
                'assigned_to' => $targetUser->id,
                'redirect_option' => 'index',
                'checkout_qty' => 2,
                'sign_in_place' => 1,
            ]);

        $acceptance = CheckoutAcceptance::query()
            ->where('checkoutable_type', Consumable::class)
            ->where('checkoutable_id', $consumable->id)
            ->where('assigned_to_id', $targetUser->id)
            ->pending()
            ->latest()
            ->first();

        $this->assertNotNull($acceptance);
        $this->assertEquals(2, $acceptance->qty);
        $this->assertDatabaseCount('checkout_acceptances', 1);

        $response->assertStatus(302)
            ->assertRedirect(route('account.accept.item', $acceptance));
    }

    public function test_consumable_checkout_stores_sign_in_place_preference_in_session()
    {
        $targetUser = User::factory()->create();
        $consumable = Consumable::factory()->create();

        $response = $this->actingAs(User::factory()->admin()->create())
            ->post(route('consumables.checkout.store', $consumable), [
                'assigned_to' => $targetUser->id,
                'redirect_option' => 'index',
                'checkout_qty' => 1,
                'sign_in_place' => 1,
            ]);

        $response->assertSessionHas('sign_in_place', true);
    }

    public function test_checkout_stamps_consumed_at_when_auto_consume_flag_is_on()
    {
        $consumable = Consumable::factory()->create([
            'qty' => 5,
            'auto_consume_on_checkout' => true,
        ]);
        $user = User::factory()->create();

        $this->actingAs(User::factory()->checkoutConsumables()->create())
            ->post(route('consumables.checkout.store', $consumable), [
                'assigned_user' => $user->id,
                'checkout_qty' => 2,
            ]);

        $pivots = \Illuminate\Support\Facades\DB::table('consumables_users')
            ->where('consumable_id', $consumable->id)
            ->get();

        $this->assertCount(2, $pivots);
        foreach ($pivots as $pivot) {
            $this->assertNotNull($pivot->consumed_at, 'consumed_at should be stamped at checkout when auto_consume_on_checkout is true');
        }
    }

    public function test_checkout_leaves_consumed_at_null_when_auto_consume_flag_is_off()
    {
        $consumable = Consumable::factory()->create([
            'qty' => 5,
            'auto_consume_on_checkout' => false,
        ]);
        $user = User::factory()->create();

        $this->actingAs(User::factory()->checkoutConsumables()->create())
            ->post(route('consumables.checkout.store', $consumable), [
                'assigned_user' => $user->id,
                'checkout_qty' => 2,
            ]);

        $pivots = \Illuminate\Support\Facades\DB::table('consumables_users')
            ->where('consumable_id', $consumable->id)
            ->get();

        $this->assertCount(2, $pivots);
        foreach ($pivots as $pivot) {
            $this->assertNull($pivot->consumed_at, 'consumed_at should stay null at checkout when auto_consume_on_checkout is false');
        }
    }

    public function test_cannot_check_out_more_than_physically_remain_when_units_are_held_outside_viewers_company()
    {
        $this->settings->enableMultipleFullCompanySupport();

        [$companyA, $companyB] = Company::factory()->count(2)->create();
        $userInCompanyA = User::factory()->forCompany($companyA)->create();
        $userInCompanyB = User::factory()->forCompany($companyB)->create();

        $consumable = Consumable::factory()
            ->for($companyA)
            // this can happen if FMCS was toggled on after checkouts
            ->checkedOutToUser($userInCompanyB)
            ->checkedOutToUser($userInCompanyB)
            ->create(['qty' => 2]);

        $this->assertDatabaseCount('consumables_users', 2);

        $this->actingAs(User::factory()->checkoutConsumables()->forCompany($companyA)->create())
            ->post(route('consumables.checkout.store', $consumable), [
                'assigned_user' => $userInCompanyA->id,
            ]);

        $this->assertDatabaseCount('consumables_users', 2);
    }
}
