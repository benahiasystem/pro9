<?php

namespace App\Http\Middleware;

use App\Models\Tenant\BankAccount;
use App\Support\Exact\Decimal;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Expense\Models\BankLoan;
use Modules\Expense\Models\BankLoanReason;
use Modules\Expense\Models\BankLoanType;

final class SabPwaBankLoans
{
    public static function accounts($branch)
    {
        return BankAccount::where('status', 1)->where('establishment_id', $branch)
            ->whereHas('bank', fn ($bank) => $bank->where('active', true));
    }

    public static function allows(Request $request, array $pages): bool
    {
        $action = $request->method().' '.$request->route()->uri();
        if (!in_array($action, ['POST bank_loan', 'GET bank_loan/record/{expense}'], true)) {
            return false;
        }
        $user = $request->user('web');
        $branch = $user->establishment_id;
        abort_unless($branch && in_array('bank_loan/create', $pages, true), 403);
        if ($request->isMethod('GET')) {
            $id = $request->route('expense');
            abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $id) && self::records($request)->whereKey($id)->exists(), 404);
            return true;
        }

        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles(), 422);
        abort_unless($request->input('establishment_id') === $branch, 403);
        $data = $request->validate([
            'id' => 'prohibited', 'user_id' => 'prohibited', 'external_id' => 'prohibited',
            'state_type_id' => 'prohibited', 'bank' => 'prohibited', 'payments' => 'present|array|max:0',
            'bank_account_id' => 'required|integer|min:1', 'bank_id' => 'nullable|integer|min:1',
            'bank_loan_type_id' => 'required|integer|min:1', 'loan_reason_id' => 'required|integer|min:1',
            'number' => 'required|integer|min:1|max:2147483647',
            'date_of_issue' => 'required|date_format:Y-m-d', 'time_of_issue' => 'required|date_format:H:i:s',
            'currency_type_id' => 'required|in:VES,USD', 'exchange_rate_sale' => 'required|numeric|gt:0',
            'items' => 'required|array|min:1|max:200', 'items.*' => 'array',
            'items.*.description' => ['required', 'string', 'max:255', 'not_regex:/[<>]/'],
            'items.*.total_interest' => 'required|numeric|min:0', 'items.*.total_ingress' => 'required|numeric|gt:0',
            'items.*.total' => 'required|numeric|gt:0', 'items.*.currency_type_id' => 'required|same:currency_type_id',
            'total' => 'required|numeric|gt:0', 'fee' => 'required|array|min:1|max:600',
            'fee.*.date' => 'required|date_format:Y-m-d|after_or_equal:date_of_issue',
            'fee.*.amount' => 'required|numeric|gt:0', 'fee.*.currency_type_id' => 'nullable|same:currency_type_id',
        ]);
        $account = self::accounts($branch)->where('currency_type_id', $data['currency_type_id'])
            ->findOrFail($data['bank_account_id']);
        abort_if(isset($data['bank_id']) && (int)$data['bank_id'] !== $account->bank_id, 403);
        BankLoanType::findOrFail($data['bank_loan_type_id']);
        BankLoanReason::findOrFail($data['loan_reason_id']);
        $data['id'] = null;
        $data['bank_id'] = $account->bank_id;
        $data['establishment_id'] = $branch;
        $data['exchange_rate_sale'] = Decimal::input($data['exchange_rate_sale'], 'exchange_rate_sale', 8, 10);
        $principal = $interest = Decimal::of(0);
        $items = [];
        foreach ($data['items'] as $index => $row) {
            $base = Decimal::input($row['total_ingress'], "items.$index.total_ingress", 2, 10);
            $charge = Decimal::input($row['total_interest'], "items.$index.total_interest", 2, 10);
            $amount = Decimal::of($base)->plus($charge);
            if (!$amount->isEqualTo(Decimal::input($row['total'], "items.$index.total", 2, 10))) {
                throw ValidationException::withMessages(['items' => 'Revise el capital y el interés de la partida.']);
            }
            $principal = $principal->plus($base);
            $interest = $interest->plus($charge);
            $items[] = ['description' => $row['description'], 'total_ingress' => $base,
                'total_interest' => $charge, 'total' => Decimal::represent($amount, 2, true)];
        }
        $data['items'] = $items;
        $data['total_ingress'] = Decimal::represent($principal, 2, true);
        $data['total_interest'] = Decimal::represent($interest, 2, true);
        $data['total'] = Decimal::input($data['total'], 'total', 2, 10);
        $schedule = Decimal::of(0);
        $fees = [];
        foreach ($data['fee'] as $index => $row) {
            $amount = Decimal::input($row['amount'], "fee.$index.amount", 2, 10);
            $schedule = $schedule->plus($amount);
            $fees[] = ['date' => $row['date'], 'amount' => $amount, 'currency_type_id' => $data['currency_type_id']];
        }
        if (!$schedule->isEqualTo($data['total']) || !$principal->plus($interest)->isEqualTo($data['total'])) {
            throw ValidationException::withMessages(['fee' => 'La suma de cuotas debe coincidir con el capital más los intereses.']);
        }
        $data['fee'] = $fees;
        $request->replace($data);
        return true;
    }

    public static function records(Request $request)
    {
        return BankLoan::withoutEagerLoads()->whereTypeUser()
            ->where('establishment_id', $request->user('web')->establishment_id)
            ->whereIn('bank_account_id', self::accounts($request->user('web')->establishment_id)->select('id'));
    }
}
