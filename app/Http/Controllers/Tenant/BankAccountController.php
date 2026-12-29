<?php
namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\BankAccountRequest;
use App\Http\Resources\Tenant\BankAccountCollection;
use App\Http\Resources\Tenant\BankAccountResource;
use App\Models\Tenant\Bank;
use App\Support\Exact\Decimal;
use Illuminate\Support\Facades\DB;
use App\Models\Tenant\BankAccount;
use App\Models\Tenant\Catalogs\CurrencyType;
use App\Models\Tenant\{
    Establishment,
    Configuration
};
use Exception;


class BankAccountController extends Controller
{
    public function index()
    {
        return redirect('list-bank-accounts');
    }

    private function accounts()
    {
        $query = BankAccount::query();
        if ($branch = request()->attributes->get('sabBankBranch')) {
            $query->where(function ($scope) use ($branch) {
                $scope->where('establishment_id', $branch);
                if (!Configuration::getRecordIndividualColumn('select_establishment_bank_account')) {
                    $scope->orWhereNull('establishment_id');
                }
            });
        }
        return $query;
    }

    public function records()
    {
        $records = $this->accounts()->get();

        return new BankAccountCollection($records);
    }

    public function create()
    {
        return redirect('list-bank-accounts');
    }

    public function tables()
    {
        $banks = Bank::all();
        $currency_types = CurrencyType::whereActive()->get();
        $establishments = Establishment::filterDataForTables()
            ->when(request()->attributes->get('sabBankBranch'), fn ($query, $branch) => $query->whereKey($branch))
            ->get();
        $select_establishment_bank_account = Configuration::getRecordIndividualColumn('select_establishment_bank_account');

        return compact('banks', 'currency_types', 'establishments', 'select_establishment_bank_account');
    }


    public function record($id)
    {
        $record = new BankAccountResource($this->accounts()->findOrFail($id));

        return $record;
    }

    public function store(BankAccountRequest $request)
    {
        $id = $request->input('id');
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        \DB::connection('tenant')->transaction(function () use ($id, $request) {
            if ($branch = $request->attributes->get('sabBankBranch')) {
                $rules = [
                    'id' => 'nullable|integer|min:1',
                    'bank_id' => 'required|integer|min:1|exists:tenant.banks,id',
                    'description' => 'required|string|max:255',
                    'number' => 'required|string|max:255',
                    'currency_type_id' => 'required|string|max:3',
                    'initial_balance' => ['required', 'regex:/^[0-9]{1,18}(?:[.][0-9]{1,12})?$/D'],
                    'show_in_documents' => 'required|boolean',
                    'establishment_id' => 'nullable|integer|min:1',
                    'select_establishment_bank_account' => 'sometimes|boolean',
                ];
                abort_if(array_diff_key($request->all(), $rules) || $request->query->count()
                    || (!is_string($request->input('initial_balance')) && !is_int($request->input('initial_balance'))), 422);
                $data = $request->validate($rules);
                $select = (bool) Configuration::getRecordIndividualColumn('select_establishment_bank_account');
                abort_if($select && !$request->filled('establishment_id'), 422);
                abort_if($request->filled('establishment_id') && (int) $data['establishment_id'] !== (int) $branch, 403);
                $data['initial_balance'] = Decimal::input($data['initial_balance'], 'initial_balance');
                $data['establishment_id'] = $select ? $branch : null;
                unset($data['select_establishment_bank_account']);
                $request->replace($data);
            }
            $bank_account = $id ? $this->accounts()->whereKey($id)->lockForUpdate()->firstOrFail() : new BankAccount();
            if ($branch) {
                if ($id) {
                    abort_unless($request->input('currency_type_id') === $bank_account->currency_type_id
                        && $bank_account->exactValue('initial_balance')->isEqualTo($request->input('initial_balance')), 422);
                    // Never rewrite a snapshot or move an existing account between establishments.
                    $request->replace($request->except(['initial_balance', 'establishment_id']));
                } else {
                    abort_unless(CurrencyType::whereActive()->whereKey($request->input('currency_type_id'))->exists(), 422);
                }
            }
            if ($bank_account->exists && $request->input('currency_type_id') !== $bank_account->currency_type_id) {
                $hasTransfers = \App\Models\Tenant\TransferAccountPayment::query()->where(function ($query) use ($bank_account) {
                    $query->where(fn ($query) => $query->where('origin_type', BankAccount::class)->where('origin_id', $bank_account->id))
                        ->orWhere(fn ($query) => $query->where('destiny_type', BankAccount::class)->where('destiny_id', $bank_account->id));
                })->exists();
                if (!$bank_account->exactValue('initial_balance')->isZero() || $bank_account->global_destination()->exists()
                    || $hasTransfers || $bank_account->bank_loan()->exists()
                    || \App\Models\Tenant\PaymentMethodType::where('bank_account_id', $bank_account->id)->exists()) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'currency_type_id' => 'No se puede cambiar la moneda de una cuenta con saldo, movimientos o métodos asociados. Registre otra cuenta.',
                    ]);
                }
            }
            $bank_account->fill($request->all());
            $bank_account->save();
        });
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########

        return [
            'success' => true,
            'message' => ($id)?'Cuenta bancaria editada con éxito':'Cuenta bancaria registrada con éxito'
        ];
    }

    public function destroy($id)
    {
        if (request()->attributes->has('sabBankBranch')) {
            return DB::connection('tenant')->transaction(function () use ($id) {
                $account = $this->accounts()->lockForUpdate()->findOrFail($id);
                $transfers = \App\Models\Tenant\TransferAccountPayment::where(function ($q) use ($id) {
                    $q->where('origin_type', BankAccount::class)->where('origin_id', $id);
                })->orWhere(function ($q) use ($id) {
                    $q->where('destiny_type', BankAccount::class)->where('destiny_id', $id);
                });
                // Fail closed if a legacy scalar differs from the saved exact snapshot.
                $inUse = !$account->exactValue('initial_balance')->isZero()
                    || !Decimal::of($account->getRawOriginal('initial_balance'))->isZero()
                    || $account->global_destination()->exists() || $transfers->exists() || $account->bank_loan()->exists()
                    || \App\Models\Tenant\PaymentMethodType::where('bank_account_id', $id)->exists()
                    || DB::connection('tenant')->table('ejb_report_configurations')
                        ->where('bank_account_pen_id', $id)->orWhere('bank_account_usd_id', $id)->exists();
                if ($inUse) {
                    return ['success' => false, 'message' => 'La cuenta tiene saldo o registros asociados.'];
                }
                $account->delete();
                return ['success' => true, 'message' => 'Cuenta bancaria eliminada con éxito'];
            });
        }
        try {
            
            $bank_account = BankAccount::findOrFail($id);
            $bank_account->delete(); 

            return [
                'success' => true,
                'message' => 'Cuenta bancaria eliminada con éxito'
            ];

        } catch (Exception $e) {

            return (\App\Database\SqlErrors::reference($e)) ? ['success' => false,'message' => 'La Cuenta bancaria esta siendo usada por otros registros, no puede eliminar'] : ['success' => false,'message' => 'Error inesperado, no se pudo eliminar la cuenta bancaria'];

        } 
    }
}
