<?php

    namespace App\Http\Controllers\Tenant;

    use App\Http\Controllers\Controller;

    use App\Http\Requests\Tenant\ColumnsToReportRequest;
    use App\Models\Tenant\ColumnsToReport;
    use App\Models\Tenant\Configuration;
    use App\Models\Tenant\User;
    use Auth;
    use Illuminate\Contracts\View\Factory;
    use Illuminate\Foundation\Application;
    use Illuminate\Support\Facades\Route;
    use Illuminate\View\View;
    use Modules\Ecommerce\Services\StorefrontAvailability;

    /**
     * Class SettingController
     *
     * @package App\Http\Controllers\Tenant
     * @mixin Controller
     */
    class SettingController extends Controller
    {
        /**
         * @return Factory|Application|View
         */
        public function listBanks()
        {
            return view('tenant.settings.list_banks');
        }

        /**
         * @return Factory|Application|View
         */
        public function listAccountBanks()
        {
            return view('tenant.settings.list_account_banks');
        }

        /**
         * @return Factory|Application|View
         */
        public function listCurrencies()
        {
            return view('tenant.settings.list_currencies');
        }


        /**
         * @return Factory|Application|View
         */
        public function listPlatforms()
        {
            return view('tenant.settings.list_platforms');
        }

        /**
         * @return Factory|Application|View
         */
        public function listAttributes()
        {
            return view('tenant.settings.list_attributes');
        }

        /**
         * @return Factory|Application|View
         */

        /**
         * @return Factory|Application|View
         */
        public function listUnits()
        {
            return view('tenant.settings.list_units');
        }

        /**
         * @return Factory|Application|View
         */
        public function listPaymentMethods()
        {
            return view('tenant.settings.list_payment_methods');
        }

        /**
         * @return Factory|Application|View
         */
        public function listIncomes()
        {
            return view('tenant.settings.list_incomes');
        }


        /**
         * @return Factory|Application|View
         */
        public function listVouchersType()
        {
            return view('tenant.settings.list_vouchers_type');
        }

        /**
         * @return Factory|Application|View
         */
        public function listReports()
        {
            $configuration = Configuration::first();
            return view('tenant.reports.list', compact('configuration'));
        }

        /**
         * @return Factory|Application|View
         */
        public function listTransferReasonTypes()
        {
            return view('tenant.settings.list_transfer_reason_types');
        }

        public function listItemAffectations()
        {
            return view('tenant.settings.list_item_affectations');
        }

        public function listOperationTypes()
        {
            return view('tenant.settings.list_operation_types');
        }

        /**
         * @return Factory|Application|View
         */
        public function indexSettings(StorefrontAvailability $storefrontAvailability)
        {
            /** @var User $user */
            $user = Auth::user();
            $companyMenu = $user->levels->firstWhere('value', 'configuration_company');
            $visualMenu = $user->levels->firstWhere('value', 'configuration_visual');
            $advanceMenu = $user->levels->firstWhere('value', 'configuration_advance');
            $showStorefrontSettings = $companyMenu !== null
                && Route::has('tenant_ecommerce_configuration')
                && $user->levels->contains('value', 'ecommerce_settings')
                && $user->searchModule('ecommerce')
                && $storefrontAvailability->isEnabled();

            return view('tenant.settings.list_settings', compact(
                'user',
                'companyMenu',
                'visualMenu',
                'advanceMenu',
                'showStorefrontSettings'
            ));
        }

        /**
         * @return Factory|Application|View
         */
        public function listExtras()
        {
            // vista blade no vue
            $configuration = Configuration::first();
            return view('tenant.settings.list_extras')->with('apk_url', $configuration->apk_url);
        }

        /**
         * Lee o Guarda
         * @param ColumnsToReportRequest $request
         *
         * @return array
         */
        public function getColumnsToDatatable(ColumnsToReportRequest  $request){

            $user = \Auth::user();
            $user_id =  (null!==$user)?$user->id:0;
            $report = $request->report;
            $columns = $request->columns;
            $updated = (bool)$request->updated;

            $cols =  ColumnsToReport::where([
                'user_id'=>$user_id,
                'report'=>$report,
            ])->first();

            if(empty($cols)){
                $systemConfig = \App\Models\System\ColumnVisibilityConfig::where('module', $report)->first();

                $cols = new ColumnsToReport([
                    'user_id' => $user_id,
                    'report'  => $report,
                    'columns' => $systemConfig ? $systemConfig->columns : $columns,
                ]);
                $cols->save();
            }
            $return = [
                'user_id'=>$user_id,
                'report'=>$report,
                'columns'=>$columns,
                'updated'=> $updated,
            ];
            if($updated !== false){
                $cols->columns = $columns;
                $cols->push();
                $return['saved'] = 1;
            }
            if ($report === 'document_index') {
                $return['columns'] = \App\Support\DocumentListColumns::merge((array) $columns, (array) $cols->columns);
                return $return;
            }
            $currencCol = $cols->columns;
            $currencColDeb = (array)$cols->columns;
            $orgCOls = $request->columns;

            foreach($columns as $index => $column){
                // Si existe una nueva columna, se envia de regreso para prevenir error en rendering
                if (isset($currencColDeb[$index])) {
                    $currentRow = (array)$currencColDeb[$index];
                    $currencCol->{$index} = (isset($currentRow['title'])) ?$currentRow: $orgCOls[$index];
                }else{
                    if(isset($column['title'])){
                        $currencCol->{$index} = $column;
                    }else{
                        // Si la columna nueva no existe
                        $orgCOls = $request->columns;
                        $currencCol->{$index} = $orgCOls[$index];
                    }
                }
            }
            $return ['columns'] = $currencCol;
            return $return;

        }
    }
