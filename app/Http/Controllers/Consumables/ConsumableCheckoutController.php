<?php

namespace App\Http\Controllers\Consumables;

use App\Actions\Acceptances\CreateCheckoutAcceptanceAction;
use App\Enums\ActionType;
use App\Events\CheckoutableCheckedOut;
use App\Helpers\Helper;
use App\Http\Controllers\Controller;
use App\Http\Requests\ConsumableCheckoutRequest;
use App\Http\Traits\CheckInOutTrait;
use App\Models\Actionlog;
use App\Models\CheckoutAcceptance;
use App\Models\CheckoutRequest;
use App\Models\Consumable;
use App\Models\ConsumableUserAssignment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ConsumableCheckoutController extends Controller
{
    use CheckInOutTrait;

    /**
     * Return a view to checkout a consumable to a user.
     *
     * @author [A. Gianotto] [<snipe@snipe.net>]
     *
     * @see ConsumableCheckoutController::store() method that stores the data.
     * @since [v1.0]
     *
     * @param  int  $id
     */
    public function create(Request $request, $id): View|RedirectResponse
    {

        if ($consumable = Consumable::find($id)) {

            $this->authorize('checkout', $consumable);

            // Make sure the category is valid
            if ($consumable->category) {

                // Make sure there is at least one available to checkout
                if ($consumable->numRemaining() <= 0) {
                    return redirect()->route('consumables.index')
                        ->with('error', trans('admin/consumables/message.checkout.unavailable', ['requested' => 1, 'remaining' => $consumable->numRemaining()]));
                }

                // Optional ?request_id hint. Present when the admin
                // reached this screen from a /requests row. Drives
                // the side-panel context box (who asked + waiting
                // list). CheckoutRequest::contextForCheckout handles
                // the URL-twiddle guards; a miss returns nulls /
                // empty so the panel renders nothing.
                $context = CheckoutRequest::contextForCheckout(
                    $request->integer('request_id') ?: null,
                    Consumable::class,
                    $consumable->id,
                );

                return view('consumables/checkout', compact('consumable'))
                    ->with('checkoutRequest', $context['checkoutRequest'])
                    ->with('otherPendingRequests', $context['otherPendingRequests']);
            }

            // Invalid category
            return redirect()->route('consumables.edit', ['consumable' => $consumable->id])
                ->with('error', trans('general.invalid_item_category_single', ['type' => trans('general.consumable')]));
        }

        // Not found
        return redirect()->route('consumables.index')->with('error', trans('admin/consumables/message.does_not_exist'));

    }

    /**
     * Saves the checkout information
     *
     * @author [A. Gianotto] [<snipe@snipe.net>]
     *
     * @see ConsumableCheckoutController::create() method that returns the form.
     * @since [v1.0]
     *
     * @param  int  $consumableId
     * @return RedirectResponse
     *
     * @throws AuthorizationException
     */
    public function store(ConsumableCheckoutRequest $request, $consumableId)
    {
        if (is_null($consumable = Consumable::find($consumableId))) {
            return redirect()->route('consumables.index')->with('error', trans('admin/consumables/message.not_found'));
        }

        $this->authorize('checkout', $consumable);
        try {
            $target = $this->determineCheckoutTarget($request);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return redirect()->route('consumables.checkout.show', $consumable)
                ->with('error', trans('admin/consumables/message.checkout.user_does_not_exist'))
                ->withInput();
        }
        $signInPlace = $request->boolean('sign_in_place') && $target instanceof User;
        if (! $consumable->canCheckoutTo($target)) {
            return redirect()->back()->with('error', trans('general.error_user_company'));
        }

        $quantity = (int) ($request->input('checkout_qty') ?? 1);

        $note = $request->input('note');
        $checkedOut = $target instanceof User
            ? $this->checkoutToUser($consumable, $target, $quantity, $note, $signInPlace)
            : $consumable->checkOut($target, $quantity, $note);

        if (! $checkedOut) {
            return redirect()->route('consumables.index')->with('error', trans('admin/consumables/message.checkout.unavailable', [
                'requested' => $quantity,
                'remaining' => $consumable->fresh()?->numRemaining() ?? 0,
            ]));
        }

        session()->put([
            'redirect_option' => $request->input('redirect_option'),
            'checkout_to_type' => $request->input('checkout_to_type'),
            'sign_in_place' => $request->boolean('sign_in_place'),
        ]);

        // When sign_in_place is requested, redirect to the acceptance/signature page
        // so the user can sign in person. The signature is attributed to the target user.
        if ($signInPlace) {
            $acceptance = CheckoutAcceptance::where('checkoutable_type', Consumable::class)
                ->where('checkoutable_id', $consumable->id)
                ->where('assigned_to_id', $target->id)
                ->pending()
                ->latest()
                ->first();

            // If requireAcceptance() is false the listener won't have created one; create it now.
            if (! $acceptance) {
                $acceptance = CreateCheckoutAcceptanceAction::run($consumable, $target, $quantity);
            }

            session([
                'sign_in_place_acceptance_id' => $acceptance->id,
                'sign_in_place_item_id' => $consumable->id,
                'sign_in_place_resource_type' => 'Consumables',
            ]);

            return redirect()->route('account.accept.item', $acceptance->id)
                ->with('success', trans('admin/consumables/message.checkout.success'));
        }

        // Redirect to the new consumable page
        return Helper::getRedirectOption($request, $consumable->id, 'Consumables')
            ->with('success', trans('admin/consumables/message.checkout.success'));
    }

    private function checkoutToUser(Consumable $consumable, User $target, int $quantity, ?string $note, bool $signInPlace): bool
    {
        return DB::transaction(function () use ($consumable, $target, $quantity, $note, $signInPlace): bool {
            $locked = Consumable::whereKey($consumable->id)->lockForUpdate()->first();
            if (! $locked || ! $locked->canCheckoutTo($target) || $locked->numRemaining() < $quantity) {
                return false;
            }

            $consumedAt = $locked->auto_consume_on_checkout ? now() : null;
            for ($i = 0; $i < $quantity; $i++) {
                $locked->users()->attach($target->id, [
                    'created_by' => auth()->id(),
                    'note' => $note,
                    'consumed_at' => $consumedAt,
                ]);
            }

            $locked->checkout_qty = $quantity;
            $checkoutLog = $locked->logCheckout($note, $target, null, $quantity);
            $event = (new CheckoutableCheckedOut($locked, $target, auth()->user(), $note, $quantity, $signInPlace))
                ->setCheckoutlog($checkoutLog);
            $locked->getConnection()->afterCommit(fn () => event($event));

            return true;
        });
    }

    /**
     * Bulk-fulfill screen. Mirrors AccessoryCheckoutController::
     * bulkFulfillCreate - see there for the design rationale.
     */
    public function bulkFulfillCreate(Consumable $consumable)
    {
        $this->authorize('checkout', $consumable);

        if ($consumable->numRemaining() <= 0) {
            return redirect()->route('consumables.show', $consumable)
                ->with('error', trans('admin/consumables/message.checkout.unavailable', [
                    'requested' => 1,
                    'remaining' => $consumable->numRemaining(),
                ]));
        }

        $pendingRequests = CheckoutRequest::pending()
            ->where('requestable_type', Consumable::class)
            ->where('requestable_id', $consumable->id)
            ->with('user')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (CheckoutRequest $r) => $r->user !== null)
            ->values();

        if ($pendingRequests->isEmpty()) {
            return redirect()->route('consumables.show', $consumable)
                ->with('info', trans('admin/hardware/message.requests.no_active'));
        }

        return view('checkouts/fulfill-multiple', [
            'item' => $consumable,
            'pendingRequests' => $pendingRequests,
            'formRoute' => route('consumables.fulfill-requests.store', $consumable),
            'remaining' => (int) $consumable->numRemaining(),
        ]);
    }

    /**
     * Iterate + fulfill. See AccessoryCheckoutController::
     * bulkFulfillStore for the shared per-row/partial-success
     * pattern.
     */
    public function bulkFulfillStore(Request $request, Consumable $consumable): RedirectResponse
    {
        $this->authorize('checkout', $consumable);

        // Checkboxes post as enabled_requests[<request_id>]="1",
        // keyed by request id (unchecked boxes don't post at all).
        $enabledIds = collect(array_keys((array) $request->input('enabled_requests', [])))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($enabledIds->isEmpty()) {
            return redirect()->route('consumables.fulfill-requests.create', $consumable)
                ->with('error', trans('admin/hardware/message.requests.no_selection'));
        }

        $qtyInputs = (array) $request->input('qty', []);
        $userInputs = (array) $request->input('user_id', []);
        $noteInputs = (array) $request->input('notes', []);

        $requests = CheckoutRequest::pending()
            ->where('requestable_type', Consumable::class)
            ->where('requestable_id', $consumable->id)
            ->whereIn('id', $enabledIds)
            ->with('user')
            ->get()
            ->keyBy('id');

        $adminUser = auth()->user();
        $fulfilled = 0;
        $errors = [];

        foreach ($enabledIds as $requestId) {
            /** @var CheckoutRequest|null $checkoutRequest */
            $checkoutRequest = $requests->get($requestId);
            if (! $checkoutRequest) {
                $errors[] = trans('admin/hardware/message.requests.row_stale', ['id' => $requestId]);

                continue;
            }

            $targetUserId = (int) ($userInputs[$requestId] ?? $checkoutRequest->user_id);
            $qty = (int) ($qtyInputs[$requestId] ?? $checkoutRequest->quantity);
            $note = $noteInputs[$requestId] ?? $checkoutRequest->notes;

            if ($qty < 1) {
                $errors[] = trans('admin/hardware/message.requests.row_qty_invalid', ['id' => $requestId]);

                continue;
            }

            $targetUser = User::find($targetUserId);
            if (! $targetUser) {
                $errors[] = trans('admin/hardware/message.requests.row_user_missing', ['id' => $requestId]);

                continue;
            }

            if (! $consumable->canCheckoutTo($targetUser)) {
                $errors[] = trans('admin/hardware/message.requests.row_company_mismatch', [
                    'id' => $requestId,
                    'user' => $targetUser->display_name,
                ]);

                continue;
            }

            $overAllocated = false;

            DB::transaction(function () use ($consumable, $targetUser, $qty, $note, &$overAllocated): void {
                $locked = Consumable::whereKey($consumable->id)->lockForUpdate()->first();

                if (! $locked || $locked->numRemaining() < $qty) {
                    $overAllocated = true;

                    return;
                }

                $overAllocated = ! $locked->checkOut($targetUser, $qty, $note);
            });

            if ($overAllocated) {
                $errors[] = trans('admin/hardware/message.requests.row_over_allocated', ['id' => $requestId]);

                continue;
            }

            $fulfilled++;
        }

        $summary = trans('admin/hardware/message.requests.bulk_summary', [
            'fulfilled' => $fulfilled,
            'total' => $enabledIds->count(),
        ]);

        return redirect()->route('requests.index')
            ->with($fulfilled > 0 ? 'success' : 'warning', $summary)
            ->with('multi_error_messages', $errors);
    }

    /**
     * Mark a single consumable_users pivot row as consumed. One-way:
     * once set, consumed_at never clears, so an already-consumed row
     * no-op redirects. Gated on consumables.checkout per the design
     * decision to let the same permission that distributes units also
     * close them out. Writes an audit-log entry so the lifecycle shows
     * up in the item's history tab.
     */
    public function consume(Consumable $consumable, ConsumableUserAssignment $assignment): RedirectResponse
    {
        $this->authorize('checkout', $consumable);

        if ($assignment->consumable_id !== $consumable->id) {
            abort(404);
        }

        if ($assignment->isConsumed()) {
            return redirect()->route('consumables.show', $consumable)
                ->with('warning', trans('admin/consumables/message.consumed.already'));
        }

        if (! $assignment->markConsumed()) {
            return redirect()->route('consumables.show', $consumable)
                ->with('error', trans('admin/consumables/message.consumed.error'));
        }

        $this->writeConsumeLog($consumable, $assignment);

        return redirect()->route('consumables.show', $consumable)
            ->with('success', trans('admin/consumables/message.consumed.success'));
    }

    public function returnToStock(Consumable $consumable, int $assignment): RedirectResponse
    {
        $this->authorize('checkout', $consumable);

        $returned = DB::transaction(function () use ($consumable, $assignment): bool {
            $locked = Consumable::query()->lockForUpdate()->findOrFail($consumable->id);
            $assignment = $locked->consumableAssignments()->lockForUpdate()->find($assignment);
            abort_if($assignment === null, 404);
            if ($assignment->isConsumed() || ! $assignment->delete()) {
                return false;
            }

            $acceptance = CheckoutAcceptance::pending()
                ->where('checkoutable_type', $locked->getMorphClass())
                ->where('checkoutable_id', $locked->id)
                ->where('assigned_to_id', $assignment->assigned_to)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($acceptance) {
                if (($acceptance->qty ?? 1) > 1) {
                    $acceptance->decrement('qty');
                } else {
                    $acceptance->delete();
                }
            }

            $locked->logAndSave(ActionType::CheckinFrom, function (Consumable $item) use ($assignment): void {
                $item->setLogTarget($assignment->user);
                $item->setLogQuantity(1);
            });

            return true;
        });

        return redirect()->route('consumables.show', $consumable)->with(
            $returned ? 'success' : 'error',
            trans($returned ? 'admin/consumables/message.return_to_stock.success' : 'admin/consumables/message.return_to_stock.unavailable'),
        );
    }

    /**
     * Confirmation view for marking several pivot rows consumed at
     * once. The POST comes from the bootstrap-table bulk-actions
     * dropdown on the consumable show page's assigned tab. Already-
     * consumed rows and cross-consumable rows are filtered out here
     * so the confirmation page only lists valid targets.
     */
    public function bulkConsumeShow(Request $request): View|RedirectResponse
    {
        $pivotIds = (array) $request->input('ids', []);
        if ($pivotIds === []) {
            return redirect()->back()
                ->with('error', trans('admin/consumables/message.consumed.no_rows_selected'));
        }

        $assignments = ConsumableUserAssignment::with('consumable', 'user')
            ->whereIn('id', $pivotIds)
            ->whereNull('consumed_at')
            ->get();

        if ($assignments->isEmpty()) {
            return redirect()->back()
                ->with('error', trans('admin/consumables/message.consumed.no_rows_selected'));
        }

        // Every row has to belong to the same parent consumable since
        // this flow runs off the show page's assigned tab. Mixed-parent
        // submissions are a sign the UI was tampered with, so bail.
        $consumableIds = $assignments->pluck('consumable_id')->unique();
        if ($consumableIds->count() !== 1) {
            return redirect()->back()
                ->with('error', trans('admin/consumables/message.consumed.no_rows_selected'));
        }

        $consumable = $assignments->first()->consumable;
        $this->authorize('checkout', $consumable);

        return view('consumables.bulk-consume', [
            'consumable' => $consumable,
            'assignments' => $assignments,
            'ids' => $assignments->pluck('id')->all(),
        ]);
    }

    public function bulkConsumeStore(Request $request): RedirectResponse
    {
        $pivotIds = (array) $request->input('ids', []);
        if ($pivotIds === []) {
            return redirect()->route('consumables.index')
                ->with('error', trans('admin/consumables/message.consumed.no_rows_selected'));
        }

        $assignments = ConsumableUserAssignment::with('consumable')
            ->whereIn('id', $pivotIds)
            ->whereNull('consumed_at')
            ->get();

        if ($assignments->isEmpty()) {
            return redirect()->route('consumables.index')
                ->with('error', trans('admin/consumables/message.consumed.no_rows_selected'));
        }

        $consumableIds = $assignments->pluck('consumable_id')->unique();
        if ($consumableIds->count() !== 1) {
            return redirect()->route('consumables.index')
                ->with('error', trans('admin/consumables/message.consumed.no_rows_selected'));
        }

        $consumable = $assignments->first()->consumable;
        $this->authorize('checkout', $consumable);

        // Single-shot UPDATE + one summary Actionlog with quantity=N.
        // Per-row logs would flood the dashboard activity feed on
        // batch close-outs. The pivot's consumed_at timestamp is the
        // per-row audit trail. Single-row consume() still writes a
        // targeted log.
        $consumed = ConsumableUserAssignment::whereIn('id', $assignments->pluck('id'))
            ->outstanding()
            ->update(['consumed_at' => now()]);

        if ($consumed > 0) {
            $this->writeBulkConsumeLog($consumable, $consumed);
        }

        return redirect()->route('consumables.show', $consumable)
            ->with('success', trans_choice('admin/consumables/message.consumed.bulk_success', $consumed, ['count' => $consumed]));
    }

    private function writeConsumeLog(Consumable $consumable, ConsumableUserAssignment $assignment): void
    {
        $consumable->logAndSave(ActionType::Consumed, function ($cons) use ($assignment) {
            $cons->setLogTarget($assignment->user);
        });
    }

    private function writeBulkConsumeLog(Consumable $consumable, int $count): void
    {
        $log = new Actionlog;
        $log->item_type = Consumable::class;
        $log->item_id = $consumable->id;
        $log->created_by = auth()->id();
        $log->quantity = $count;
        $log->logaction('consumed');
    }
}
