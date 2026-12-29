<?php

namespace App\Http\Middleware;

use App\Models\Tenant\{Cash, PaymentMethodType};
use App\Models\Tenant\Catalogs\CurrencyType;
use App\Support\Exact\Decimal;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Finance\Models\{Income, IncomeReason, IncomeType};

final class SabPwaIncome
{
    public static function visible(Request $request)
    {
        return Income::withoutEagerLoads()->whereTypeUser()
            ->where('establishment_id', $request->user('web')->establishment_id);
    }

    public static function allows(Request $request, array $pages): bool
    {
        $action = $request->method().' '.$request->route()->uri();
        if (!in_array($action, ['POST finances/income', 'GET finances/income/record/{record}',
            'GET finances/income/print/{external_id}/{format?}'], true)) {
            return false;
        }
        $user = $request->user('web');
        abort_unless(in_array('finances/income/create', $pages, true) && $user->establishment_id, 403);
        if ($action === 'GET finances/income/record/{record}') {
            abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $request->route('record')), 404);
            return true;
        }
        if ($action === 'GET finances/income/print/{external_id}/{format?}') {
            abort_unless($request->route('format') === 'a4' && Str::isUuid($request->route('external_id')), 404);
            return true;
        }

        abort_unless($request->input('establishment_id') === $user->establishment_id, 403);
        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles(), 422);
        $data = $request->validate([
            'id' => 'prohibited', 'user_id' => 'prohibited', 'external_id' => 'prohibited', 'number' => 'prohibited',
            'income_type_id' => 'required|integer|min:1', 'income_reason_id' => 'required|integer|min:1',
            'customer' => ['required', 'string', 'max:150', 'not_regex:/[<>]/'],
            'currency_type_id' => 'required|in:VES,USD', 'exchange_rate_sale' => 'required|numeric|gt:0',
            'date_of_issue' => 'required|date_format:Y-m-d', 'time_of_issue' => 'required|date_format:H:i:s',
            'total' => 'required|numeric|gt:0', 'items' => 'required|array|min:1|max:200',
            'items.*.description' => ['required','string','max:255','not_regex:/[<>]/'],
            'items.*.currency_type_id' => 'required|same:currency_type_id',
            'items.*.total' => 'required|numeric|gt:0',
            'payments' => 'required|array|min:1|max:50',
            'payments.*' => 'array:id,income_id,date_of_payment,payment_method_type_id,payment_destination_id,reference,payment,currency_type_id,exchange_rate,exchange_rate_source,exchange_rate_date,original_amount,collection_kind,operation_key,tendered_amount,financial_intermediation',
            'payments.*.id' => 'prohibited', 'payments.*.income_id' => 'prohibited',
            'payments.*.date_of_payment' => 'required|date_format:Y-m-d',
            'payments.*.payment_destination_id' => 'required|in:cash',
            'payments.*.payment_method_type_id' => 'required|string|max:20',
            'payments.*.payment' => 'required|numeric|gt:0',
            'payments.*.original_amount' => 'required|numeric|gt:0',
            'payments.*.currency_type_id' => 'required|same:currency_type_id',
            'payments.*.reference' => ['nullable', 'string', 'max:255', 'not_regex:/[<>]/'],
        ]);
        IncomeReason::findOrFail($data['income_reason_id']);
        IncomeType::findOrFail($data['income_type_id']);
        CurrencyType::whereActive()->findOrFail($data['currency_type_id']);
        $data['establishment_id'] = $user->establishment_id;
        $data['exchange_rate_sale'] = Decimal::input($data['exchange_rate_sale'], 'exchange_rate_sale', 8, 10);
        $data['total'] = Decimal::input($data['total'], 'total', 2, 10);
        $data['id'] = null;
        $rows = [];
        foreach ($data['items'] as $i => $line) {
            $rows[] = ['description' => $line['description'], 'total' => Decimal::input($line['total'], "items.$i.total", 2, 10)];
        }
        $data['items'] = $rows;
        $methods = PaymentMethodType::active()->where('collection_kind', 'cash')->where('currency_type_id', $data['currency_type_id'])
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
        $applied = Decimal::of(0);
        foreach ($data['payments'] as $i => $row) {
            abort_unless(in_array($row['payment_method_type_id'], $methods, true), 403);
            $value = Decimal::input($row['original_amount'], "payments.$i.original_amount", 2, 10);
            if (!Decimal::of($value)->isEqualTo(Decimal::input($row['payment'], "payments.$i.payment", 2, 10))) {
                throw ValidationException::withMessages(['payments' => 'El importe recibido debe coincidir con el pago.']);
            }
            $applied = $applied->plus($value);
        }
        if (!$applied->isEqualTo($data['total']) || !Decimal::sum(array_column($rows, 'total'))->isEqualTo($data['total'])) {
            throw ValidationException::withMessages(['total' => 'Las partidas y el efectivo deben coincidir con el total del ingreso.']);
        }
        $request->replace($data);
        return true;
    }
}
