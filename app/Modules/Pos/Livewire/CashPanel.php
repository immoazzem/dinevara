<?php

namespace App\Modules\Pos\Livewire;

use App\Modules\Billing\Actions\CashActions;
use App\Modules\Billing\Models\CashRegister;
use App\Modules\Billing\Models\CashRegisterSession;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\RolePermissions;
use App\Modules\Tenancy\TenantContext;
use App\Support\BusinessDate;
use App\Support\Money;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * Cash management panel (P1-06 corrective pass): cashier-entered
 * opening float, non-sale cash movements, close-out with counted cash
 * and variance, and the Z-report. All amounts are parsed from decimal
 * strings into integer minor units.
 *
 * Financial controls (spec section 10): cashiers open and
 * count; managers/owners record movements and finalize
 * close-out; the Z-report is restricted to owner/manager/
 * accountant. Every action re-checks its permission
 * server-side and hides unavailable controls.
 */
class CashPanel extends Component
{
    public string $openingFloat = '';

    public string $movementType = 'out';

    public string $movementAmount = '';

    public string $movementReason = '';

    public string $countedCash = '';

    public string $message = '';

    public ?int $lastVarianceMinor = null;

    public function hydrate(): void
    {
        $context = app(TenantContext::class);
        // Branch-assigned staff always operate their own branch.
        $assigned = $context->membership()?->branch()->first();
        if ($assigned) {
            $context->setBranch($assigned);
        } elseif (! $context->branch()) {
            $branch = $context->get()?->branches()->orderBy('id')->first();
            if ($branch) {
                $context->setBranch($branch);
            }
        }
    }

    private function membership(): ?TenantMembership
    {
        return app(TenantContext::class)->membership();
    }

    private function can(string $ability): bool
    {
        return RolePermissions::allows($this->membership(), $ability);
    }

    private function guard(string $ability): void
    {
        abort_unless($this->can($ability), 403, 'You do not have permission for this cash operation.');
    }

    public function openRegister(): void
    {
        $this->guard('cash.open');
        $branch = app(TenantContext::class)->branch();
        try {
            $float = Money::parseDecimal($this->openingFloat)->minor;
        } catch (\InvalidArgumentException) {
            $this->message = 'Enter the opening float as a number, e.g. 1000 or 1000.50.';

            return;
        }

        $register = CashRegister::query()->where('branch_id', $branch->id)->first()
            ?? CashRegister::create(['tenant_id' => $branch->tenant_id, 'branch_id' => $branch->id, 'name' => 'Counter']);

        try {
            app(CashActions::class)->openRegister($register, $float, app(TenantContext::class)->membership());
            $this->message = 'Register opened with '.Money::of($float)->format().' float.';
            $this->openingFloat = '';
            $this->lastVarianceMinor = null;
        } catch (ValidationException $e) {
            $this->message = collect($e->errors())->flatten()->first() ?? 'Could not open register.';
        }
    }

    public function recordMovement(): void
    {
        $this->guard('cash.movements');
        $session = $this->openSession();
        if (! $session) {
            $this->message = 'Open the register first.';

            return;
        }
        try {
            $amount = Money::parseDecimal($this->movementAmount)->minor;
        } catch (\InvalidArgumentException) {
            $this->message = 'Enter the movement amount as a number.';

            return;
        }
        try {
            app(CashActions::class)->recordMovement($session, $this->movementType, $amount, $this->movementReason !== '' ? $this->movementReason : null, app(TenantContext::class)->membership());
            $this->message = 'Cash movement recorded.';
            $this->movementAmount = '';
            $this->movementReason = '';
        } catch (ValidationException $e) {
            $this->message = collect($e->errors())->flatten()->first() ?? 'Could not record movement.';
        }
    }

    /** Record the close-out count; a manager finalizes the close. */
    public function recordCount(): void
    {
        $this->guard('cash.count');
        $session = $this->openSession();
        if (! $session) {
            $this->message = 'No open register session.';

            return;
        }
        try {
            $counted = Money::parseDecimal($this->countedCash)->minor;
        } catch (\InvalidArgumentException) {
            $this->message = 'Enter the counted cash as a number.';

            return;
        }
        app(CashActions::class)->recordCount($session, $counted, $this->membership());
        $this->message = 'Count recorded: '.Money::of($counted)->format().'. A manager closes the register to finalize.';
    }

    public function closeRegister(): void
    {
        $this->guard('cash.close');
        $session = $this->openSession();
        if (! $session) {
            $this->message = 'No open register session.';

            return;
        }
        try {
            $counted = Money::parseDecimal($this->countedCash)->minor;
        } catch (\InvalidArgumentException) {
            $this->message = 'Enter the counted cash as a number.';

            return;
        }
        $closed = app(CashActions::class)->closeRegister($session, $counted, app(TenantContext::class)->membership());
        $this->lastVarianceMinor = $closed->variance_minor;
        $this->message = 'Register closed. Expected '.Money::of($closed->expected_cash_minor)->format()
            .', counted '.Money::of($counted)->format()
            .', variance '.Money::of($closed->variance_minor)->format().'.';
        $this->countedCash = '';
    }

    private function openSession(): ?CashRegisterSession
    {
        $branch = app(TenantContext::class)->branch();

        return $branch
            ? CashRegisterSession::query()->where('branch_id', $branch->id)->where('status', 'open')->first()
            : null;
    }

    public function money(int $minor): string
    {
        return Money::of($minor)->format();
    }

    public function render()
    {
        $branch = app(TenantContext::class)->branch();
        $session = $this->openSession();
        // Prefill the manager's close form with the recorded count.
        if ($session?->counted_cash_minor !== null && $this->countedCash === '') {
            $this->countedCash = number_format($session->counted_cash_minor / 100, 2, '.', '');
        }
        $canZReport = $this->can('cash.zreport');
        $zReport = $branch && $canZReport
            ? app(CashActions::class)->zReport($branch->id, BusinessDate::forBranch($branch), $this->membership())
            : null;

        return view('livewire.pos.cash-panel', [
            'session' => $session,
            'expectedCash' => $session?->expectedCashMinor(),
            'zReport' => $zReport,
            'canOpen' => $this->can('cash.open'),
            'canCount' => $this->can('cash.count'),
            'canClose' => $this->can('cash.close'),
            'canMove' => $this->can('cash.movements'),
            'canZReport' => $canZReport,
        ]);
    }
}
