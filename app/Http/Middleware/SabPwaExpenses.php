<?php

namespace App\Http\Middleware;

use App\Models\Tenant\Catalogs\CurrencyType;
use App\Models\Tenant\Person;
use App\Support\Exact\Decimal;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Expense\Models\{Expense, ExpenseReason, ExpenseType};

final class SabPwaExpenses
{
    public static function visible(Request $request)
    {
        return Expense::withoutEagerLoads()->whereTypeUser()
            ->where('establishment_id', $request->user('web')->establishment_id);
    }

    public static function allows(Request $request, array $pages): bool
    {
        $action = $request->method().' '.$request->route()->uri();
        if (in_array($action, ['GET expense-payments/expense/{expense_id}', 'GET expense-payments/records/{expense_id}'], true)) {
            $id = $request->route('expense_id');
            abort_unless(in_array('expenses', $pages, true) && $request->user('web')->establishment_id, 403);
            abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $id) && self::visible($request)->whereKey($id)->exists(), 404);
            return true;
        }
        if (!in_array($action, ['POST expenses', 'GET expenses/record/{expense}', 'GET expenses/print/{external_id}/{format?}'], true)) {
            return false;
        }
        $user = $request->user('web');
        $allowed = $request->isMethod('GET') ? ['expenses', 'expenses/create'] : ['expenses/create'];
        abort_unless(array_intersect($allowed, $pages) && $user->establishment_id, 403);
        if ($action === 'GET expenses/record/{expense}') {
            abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $request->route('expense')), 404);
            return true;
        }
        if ($action === 'GET expenses/print/{external_id}/{format?}') {
            abort_unless($request->route('format') === 'a4' && Str::isUuid($request->route('external_id'))
                && self::visible($request)->where('external_id', $request->route('external_id'))->exists(), 404);
            return true;
        }
        abort_unless($user->canAccessSuppliers(true) && $request->input('establishment_id') === $user->establishment_id, 403);
        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles(), 422);
        $data = $request->validate([
            'id' => 'prohibited', 'user_id' => 'prohibited', 'external_id' => 'prohibited', 'payments' => 'present|array|max:0',
            'establishment_id' => 'required|integer|min:1', 'expense_type_id' => 'required|integer|min:1',
            'expense_reason_id' => 'required|integer|min:1', 'supplier_id' => 'required|integer|min:1',
            'number' => ['required_unless:expense_type_id,4', 'nullable', 'string', 'max:45', 'regex:/^[A-Za-z0-9.\\/-]+$/D'],
            'date_of_issue' => 'required|date_format:Y-m-d', 'time_of_issue' => 'required|date_format:H:i:s',
            'currency_type_id' => 'required|in:VES,USD', 'exchange_rate_sale' => 'required|numeric|gt:0',
            'total' => 'required|numeric|gt:0', 'items' => 'required|array|min:1|max:200',
            'items.*.id' => 'prohibited', 'items.*.expense_id' => 'prohibited',
            'items.*.description' => ['required','string','max:255','not_regex:/[<>]/'],
            'items.*.currency_type_id' => 'required|same:currency_type_id',
            'items.*.total' => 'required|numeric|gt:0',
        ]);
        Person::whereType('suppliers')->whereIsEnabled()->findOrFail($data['supplier_id']);
        ExpenseType::findOrFail($data['expense_type_id']);
        ExpenseReason::findOrFail($data['expense_reason_id']);
        CurrencyType::whereActive()->findOrFail($data['currency_type_id']);
        $data['id'] = null;
        $data['number'] = $data['number'] ?? null;
        $data['exchange_rate_sale'] = Decimal::input($data['exchange_rate_sale'], 'exchange_rate_sale', 8, 10);
        $data['total'] = Decimal::input($data['total'], 'total', 2, 10);
        $items = [];
        foreach ($data['items'] as $index => $item) {
            $items[] = ['description' => $item['description'], 'total' => Decimal::input($item['total'], "items.$index.total", 2, 10)];
        }
        if (!Decimal::sum(array_column($items, 'total'))->isEqualTo($data['total'])) {
            throw ValidationException::withMessages(['total' => 'El monto debe coincidir con la suma de las partidas.']);
        }
        $data['items'] = $items;
        $request->replace($data);
        return true;
    }
}
