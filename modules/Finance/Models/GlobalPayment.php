<?php
// ######## INICIO MODALIDAD DE EMISIÓN FISCAL ########

    namespace Modules\Finance\Models;

    use App\Models\Tenant\Bank;
    use App\Models\Tenant\Cash;
    use App\Models\Tenant\DocumentPayment;
    use App\Models\Tenant\PaymentMethodType;
    use App\Models\Tenant\ModelTenant;
    use App\Models\Tenant\PurchasePayment;
    use App\Models\Tenant\PurchaseSettlementPayment;
    use App\Models\Tenant\SaleNotePayment;
    use App\Models\Tenant\FiscalEnvironment;
    use App\Models\Tenant\TransferAccountPayment;
    use App\Models\Tenant\User;
    use Carbon\Carbon;
    use Eloquent;
    use Exception;
    use App\Tenancy\Traits\UsesTenantConnection;
    use Illuminate\Database\Eloquent\Builder;
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Database\Eloquent\Relations\BelongsTo;
    use Illuminate\Database\Eloquent\Relations\MorphTo;
    use Illuminate\Database\QueryException;
    use Illuminate\Support\HigherOrderCollectionProxy;
    use Modules\Expense\Models\BankLoan;
    use Modules\Expense\Models\BankLoanPayment;
    use Modules\Expense\Models\ExpensePayment;
    use Modules\Pos\Models\CashTransaction;
    use Modules\Sale\Models\ContractPayment;
    use Modules\Sale\Models\QuotationPayment;
    use Modules\Sale\Models\TechnicalServicePayment;
    use Modules\Hotel\Models\HotelRentItemPayment;


    /**
     * Modules\Finance\Models\GlobalPayment
     *
     * @property int                          $id
     * @property string                       $fiscal_environment
     * @property int|null                     $destination_id
     * @property string                       $destination_type
     * @property int                          $payment_id
     * @property string                       $payment_type
     * @property int|null                     $user_id
     * @property Carbon|null                  $created_at
     * @property Carbon|null                  $updated_at
     * @property FiscalEnvironment                     $fiscal_environment_type
     * @property User|null                    $user
     * @property-read CashTransaction         $cas_transaction
     * @property-read ContractPayment         $con_payment
     * @property-read Model|Eloquent          $destination
     * @property-read DocumentPayment         $doc_payments
     * @property-read TransferAccountPayment  $transfers_accounts
     * @property-read ExpensePayment          $exp_payment
     * @property-read mixed                   $data_person
     * @property-read mixed                   $destination_description
     * @property-read mixed                   $instance_type
     * @property-read mixed                   $instance_type_description
     * @property-read mixed                   $type_movement
     * @property-read mixed                   $type_record
     * @property-read IncomePayment           $inc_payment
     * @property-read Model|Eloquent          $payment
     * @property-read PurchasePayment         $pur_payment
     * @property-read QuotationPayment        $quo_payment
     * @property-read SaleNotePayment         $sln_payments
     * @property-read TechnicalServicePayment $tec_serv_payment
     * @method static Builder|GlobalPayment newModelQuery()
     * @method static Builder|GlobalPayment newQuery()
     * @method static Builder|GlobalPayment query()
     * @method static Builder|GlobalPayment whereDefinePaymentType($payment_type)
     * @method static Builder|GlobalPayment whereFilterPaymentType($params)
     * @mixin ModelTenant
     */
    class GlobalPayment extends ModelTenant
    {

        use UsesTenantConnection;

        protected $fillable = [
            'fiscal_environment',
            'destination_id',
            'destination_type',
            'payment_id',
            'payment_type',
            'user_id',
            'cash_session_id',
            'report_context',
        ];

        protected $casts = [
            'report_context' => 'array',
            'destination_id' => 'int',
            'payment_id' => 'int',
            'user_id' => 'int'
        ];

        /**
         * @return BelongsTo
         */
        public function fiscal_environment_type()
        {
            return $this->belongsTo(FiscalEnvironment::class, 'fiscal_environment');
        }

        /**
         * @return MorphTo
         */
        public function destination()
        {
            return $this->morphTo();
        }

        /**
         * @return MorphTo
         */
        public function payment()
        {
            return $this->morphTo();
        }

        /**
         * @return mixed
         */
        public function doc_payments()
        {
            return $this->belongsTo(DocumentPayment::class, 'payment_id')
                ->wherePaymentType(DocumentPayment::class);
        }

        /**
         * Filtra las transferencias
         *
         * @return mixed
         */
        public function transfers_accounts()
        {
            return $this
                ->belongsTo(TransferAccountPayment::class, 'payment_id')
                ->wherePaymentType(TransferAccountPayment::class);

        }

        /**
         * @return mixed
         */
        public function exp_payment()
        {
            return $this->belongsTo(ExpensePayment::class, 'payment_id')
                ->wherePaymentType(ExpensePayment::class);
        }

        public function note_refund()
        {
            return $this->belongsTo(\App\Models\Tenant\DocumentNoteRefund::class,'payment_id')->wherePaymentType(\App\Models\Tenant\DocumentNoteRefund::class);
        }

        // ######## INICIO DESEMBOLSOS DE VUELTO ########
        private function saleNoteChangeTypes($query): array
        {
            $types = [\App\Models\Tenant\SaleNoteChangeDisbursement::class];
            if ($query->getModel()->getConnection()->getSchemaBuilder()->hasTable('sale_note_change_lines')) {
                $types[] = \App\Models\Tenant\SaleNoteChangeLine::class;
            }
            return $types;
        }

        private function includeCashChangeDisbursements($query)
        {
            $query->orWhere(fn ($q) => $q->whereCashDestination()->whereHasMorph('payment', $this->saleNoteChangeTypes($query),
                fn ($r) => $r->whereCashPaymentMethodType()->whereHas('associated_record_payment', fn ($note) => $note->whereStateTypeAccepted())));
            if (!$query->getModel()->getConnection()->getSchemaBuilder()->hasTable('document_change_disbursements')) return $query;
            return $query->orWhere(fn ($q) => $q->whereCashDestination()->whereHasMorph('payment', [\App\Models\Tenant\DocumentChangeDisbursement::class],
                fn ($r) => $r->whereNull('reversed_at')->whereCashPaymentMethodType()));
        }
        // ######## FIN DESEMBOLSOS DE VUELTO ########

        /**
         * @return mixed
         */
        public function sln_payments()
        {
            return $this->belongsTo(SaleNotePayment::class, 'payment_id')
                ->wherePaymentType(SaleNotePayment::class);
        }

        /**
         * @return mixed
         */
        public function pur_payment()
        {
            return $this->belongsTo(PurchasePayment::class, 'payment_id')
                ->wherePaymentType(PurchasePayment::class);
        }

        public function pur_settl_payment()
        {
            return $this->belongsTo(PurchaseSettlementPayment::class, 'payment_id')
                ->wherePaymentType(PurchaseSettlementPayment::class);
        }

        /**
         * @return mixed
         */
        public function quo_payment()
        {
            return $this->belongsTo(QuotationPayment::class, 'payment_id')
                ->wherePaymentType(QuotationPayment::class);
        }

        /**
         * @return mixed
         */
        public function con_payment()
        {
            return $this->belongsTo(ContractPayment::class, 'payment_id')
                ->wherePaymentType(ContractPayment::class);
        }

        /**
         * @return mixed
         */
        public function bank_loan_payment()
        {
            return $this->belongsTo(BankLoanPayment::class, 'payment_id')
                ->wherePaymentType(BankLoanPayment::class);
        }

        /**
         * 
         * Pagos relacionados a la renta de hotel y productos
         * 
         * @return mixed
         */
        public function hotel_rent_item_payment()
        {
            return $this->belongsTo(HotelRentItemPayment::class, 'payment_id')
                        ->wherePaymentType(HotelRentItemPayment::class);
        }
        

        /**
         * @return \Illuminate\Database\Eloquent\Relations\HasManyThrough
         */
        public function bank_loan(){
            return $this->hasManyThrough(
                BankLoan::class,
                BankLoanPayment::class,
                'id',
                'id',
                'payment_id',
                'bank_loan_id'

            )
                ->whereIn('bank_loans.state_type_id', ['01', '03', '05', '07', '13']);
        }
        /**
         * @return mixed
         */
        public function inc_payment()
        {
            return $this->belongsTo(IncomePayment::class, 'payment_id')
                ->wherePaymentType(IncomePayment::class);
        }

        /**
         * @return mixed
         */
        public function cas_transaction()
        {
            return $this->belongsTo(CashTransaction::class, 'payment_id')
                ->wherePaymentType(CashTransaction::class);
        }

        /**
         * @return mixed
         */
        public function tec_serv_payment()
        {
            return $this->belongsTo(TechnicalServicePayment::class, 'payment_id')
                ->wherePaymentType(TechnicalServicePayment::class);
        }
        
        
        /**
         * 
         * Esta función genera consultas innecesarias 
         * @todo Usar en su reemplazo el método getDestinationDescriptionPayment
         *
         * @return string
         */
        public function getDestinationDescriptionAttribute()
        {
            if ($this->destination_type === Cash::class) return 'CAJA GENERAL';
            /** @var mixed|\App\Models\Tenant\BankAccount  $destination */
            $destination = $this->destination;
            try {
                $bank_id = $destination->bank_id;
                $bank = Bank::find($bank_id);
                if ($bank !== null) {
                    try {
                        return $bank->description;
                    } catch (Exception $e) {
                        // do nothing
                        return '';
                    }
                }
            } catch (Exception $e) {
                // do nothing
                return '';
            }
            return '';
            return $this->destination_type === Cash::class ? 'CAJA GENERAL' : "{$this->destination->bank->description} - {$this->destination->currency_type_id} - {$this->destination->description}";
        }

        /**
         * @return string[]
         */
        public function getDestinationDetails(): array
        {
            $data = [
                'name' => '',
                'description' => '',
            ];
            if ($this->destination_type === Cash::class) {
                $data['name'] = 'CAJA GENERAL';
                return $data;
            }
            $destination = $this->destination;
            try {
                $data['description'] = $destination->description;
                $bank_id = $destination->bank_id;
                $bank = Bank::find($bank_id);
                if ($bank !== null) {
                    try {
                        $data['name'] = $bank->description;
                    } catch (Exception $e) {
                        // do nothing

                    }
                }
            } catch (Exception $e) {
                // do nothing
            }
            return $data;

        }

        /**
         * @return string
         */
        public function getTypeRecordAttribute()
        {
            return $this->destination_type === Cash::class ? 'cash' : 'bank_account';
        }
        

        /**
         * 
         * Determina si tiene como destino caja general
         *
         * @return bool
         */
        public function isCashDestination()
        {
            return $this->destination_type === Cash::class;
        }


        /**
         * @return string
         */
        public function getInstanceTypeAttribute()
        {
            $instance_type = [
                PaymentCommission::class => 'bank_commission',
                HotelRentItemPayment::class => 'hotel_rent_item_payment',
                \App\Models\Tenant\DocumentNoteRefund::class => 'note_refund',
                \App\Models\Tenant\DocumentChangeDisbursement::class => 'change_disbursement',
                \App\Models\Tenant\SaleNoteChangeDisbursement::class => 'change_disbursement',
                \App\Models\Tenant\SaleNoteChangeLine::class => 'change_disbursement',
                DocumentPayment::class => 'document',
                SaleNotePayment::class => 'sale_note',
                PurchasePayment::class => 'purchase',
                PurchaseSettlementPayment::class => 'purchase_settlement',
                ExpensePayment::class => 'expense',
                QuotationPayment::class => 'quotation',
                ContractPayment::class => 'contract',
                BankLoanPayment::class => 'bank_loan_payment',
                BankLoan::class => 'bank_loan',
                IncomePayment::class => 'income',
                CashTransaction::class => 'cash_transaction',
                TechnicalServicePayment::class => 'technical_service',
                TransferAccountPayment ::class => 'transfer_account',
            ];

            return $instance_type[$this->payment_type];
        }

        public function getInstanceTypeDescriptionAttribute()
        {

            $description = null;

            switch ($this->instance_type) {
                case 'bank_commission':
                    $description = 'COMISIÓN BANCARIA';
                    break;
                case 'hotel_rent_item_payment':
                    $description = 'HOTEL';
                    break;
                case 'note_refund':
                    $description = 'DEVOLUCIÓN POR NC';
                    break;
                case 'change_disbursement':
                    $description = 'VUELTO';
                    break;
                case 'document':
                    $description = 'CPE';
                    break;
                case 'sale_note':
                    $description = 'NOTA DE VENTA';
                    break;
                case 'purchase':
                    $description = 'COMPRA';
                    break;
                case 'purchase_settlement':
                    $description = 'LIQUIDACION COMPRA';
                    break;
                case 'expense':
                    $description = 'GASTO';
                    break;
                case 'quotation':
                    $description = 'COTIZACIÓN';
                    break;
                case 'contract':
                    $description = 'CONTRATO';
                    break;
                case 'bank_loan_payment':
                    $description = 'PAGO PRESTAMO BANCARIO';
                    break;
                case 'bank_loan':
                    $description = 'INGRESO PRESTAMO BANCARIO';
                    break;
                case 'income':
                    $description = 'INGRESO';
                    break;
                case 'cash_transaction':
                    $description = 'INGRESO';
                    break;
                case 'technical_service':
                    $description = 'SERVICIO TÉCNICO';
                    break;
            }

            return $description;
        }


        public function getTypeMovementAttribute()
        {
            $type = null;

            switch ($this->instance_type) {

                case 'document':
                case 'sale_note':
                case 'quotation':
                case 'contract':
                case 'income':
                case 'bank_loan':
                case 'cash_transaction':
                case 'technical_service':
                case 'hotel_rent_item_payment':
                    $type = 'input';
                    break;
                case 'purchase':
                case 'purchase_settlement':
                case 'bank_loan_payment':
                case 'expense':
                case 'note_refund':
                case 'change_disbursement':
                case 'bank_commission':
                    $type = 'output';
                    break;

            }

            return $type;

        }


        public function getDataPersonAttribute()
        {

            if ($this->payment instanceof PaymentCommission) {
                return $this->payment->sourceMovement?->data_person ?? (object)['name'=>'-', 'number'=>''];
            }

                $record = $this->payment->associated_record_payment;

            switch ($this->instance_type) {

                case 'hotel_rent_item_payment':
                    $customer = $record->hotel_rent->customer ?? null;
                    $person['name'] = $customer->name ?? '-';
                    $person['number'] = $customer->number ?? '';
                    break;

                case 'note_refund':
                case 'change_disbursement':
                case 'document':
                case 'sale_note':
                case 'quotation':
                case 'contract':
                case 'technical_service':
                    $person['name'] = $record->customer->name;
                    $person['number'] = $record->customer->number;
                    break;
                case 'purchase':
                case 'purchase_settlement':
                case 'expense':
                    $person['name'] = $record->supplier->name;
                    $person['number'] = $record->supplier->number;
                    break;
                case 'bank_loan':
                case 'bank_loan_payment':
                    // @todo Ajustar los datos de banco
                    $bank = $record->bank ?? '';
                    $person['name'] = $bank;//." ".__FILE__;
                    $person['number'] = "";// __LINE__;
                    break;
                case 'income':
                    $person['name'] = $record->customer;
                    $person['number'] = '';
                    break;

                case 'cash_transaction':
                    $person['name'] = '-';
                    $person['number'] = '';
            }

            if(!isset($person) || !is_array($person)){
                $person =[];
            }
            if(!isset($person['name'])) {
                $person['name'] = '-';
            }
            if(!isset($person['number'])) {
                $person['number'] = '';
            }
            return (object)$person;
        }


        /**
         * @param Builder $query
         * @param         $params
         *
         * @return Builder
         */
        public function scopeWhereFilterPaymentType(Builder $query, $params, bool $includeCommissions = true)
        {

            /** DocumentPayment  */
            $query->whereHas('doc_payments', function ($q) use ($params) {
                if ($params->date_start) {
                    $q->where('date_of_payment', '>=', $params->date_start);
                }
                if ($params->date_end) {
                    $q->where('date_of_payment', '<=', $params->date_end);
                }
                // $q->whereBetween('date_of_payment', [$params->date_start, $params->date_end])
                $q->whereHas('associated_record_payment', function ($p) use ( $params ) {
                    $p->whereStateTypeAccepted()->whereTypeUser((array)$params);
                });
            });
            $query->orWhereHasMorph('payment', [\App\Models\Tenant\DocumentNoteRefund::class], function ($q) use ($params) {
                $q->whereNull('reversed_at');
                if ($params->date_start) $q->where('date_of_payment','>=',$params->date_start);
                if ($params->date_end) $q->where('date_of_payment','<=',$params->date_end);
                $q->whereHas('document', fn ($d)=>$d->whereTypeUser((array)$params));
            });
            if ($query->getModel()->getConnection()->getSchemaBuilder()->hasTable('document_change_disbursements')) {
                $query->orWhereHasMorph('payment', [\App\Models\Tenant\DocumentChangeDisbursement::class], function ($q) use ($params) {
                    $q->whereNull('reversed_at');
                    if ($params->date_start) $q->where('date_of_payment','>=',$params->date_start);
                    if ($params->date_end) $q->where('date_of_payment','<=',$params->date_end);
                    $q->whereHas('document', fn ($d) => $d->whereTypeUser((array)$params));
                });
            }
            $query->orWhereHasMorph('payment', $this->saleNoteChangeTypes($query), function ($q) use ($params) {
                if ($params->date_start) $q->where('date_of_payment','>=',$params->date_start);
                if ($params->date_end) $q->where('date_of_payment','<=',$params->date_end);
                $q->whereHas('associated_record_payment', fn ($note) => $note->whereStateTypeAccepted()->whereTypeUser((array)$params));
            });
            $query->OrWhereHas('exp_payment', function ($q) use ($params) {
                if ($params->date_start) {
                    $q->where('date_of_payment', '>=', $params->date_start);
                }
                if ($params->date_end) {
                    $q->where('date_of_payment', '<=', $params->date_end);
                }
                // $q->whereBetween('date_of_payment', [$params->date_start, $params->date_end])
                $q->whereHas('associated_record_payment', function ($p) use ($params) {
                    $p->whereStateTypeAccepted()->whereTypeUser((array)$params);
                });
            });
            /*SaleNotePayment*/
            $query->OrWhereHas('sln_payments', function ($q) use ($params) {
                if ($params->date_start) {
                    $q->where('date_of_payment', '>=', $params->date_start);
                }
                if ($params->date_end) {
                    $q->where('date_of_payment', '<=', $params->date_end);
                }
                // $q->whereBetween('date_of_payment', [$params->date_start, $params->date_end])
                $q->whereHas('associated_record_payment', function ($p) use ($params) {
                    $p->whereStateTypeAccepted()->whereTypeUser((array)$params)
                        ->whereNotChanged();
                });
            });
            /*PurchasePayment*/
            $query->OrWhereHas('pur_payment', function ($q) use ($params) {
                if ($params->date_start) {
                    $q->where('date_of_payment', '>=', $params->date_start);
                }
                if ($params->date_end) {
                    $q->where('date_of_payment', '<=', $params->date_end);
                }
                // $q->whereBetween('date_of_payment', [$params->date_start, $params->date_end])
                $q->whereHas('associated_record_payment', function ($p) use ($params){
                    $p->whereStateTypeAccepted()->whereTypeUser((array)$params);
                });

            });
            /*PurchasePayment*/
            $query->OrWhereHas('pur_settl_payment', function ($q) use ($params) {
                if ($params->date_start) {
                    $q->where('date_of_payment', '>=', $params->date_start);
                }
                if ($params->date_end) {
                    $q->where('date_of_payment', '<=', $params->date_end);
                }
                // $q->whereBetween('date_of_payment', [$params->date_start, $params->date_end])
                $q->whereHas('associated_record_payment', function ($p) use ($params){
                    $p->whereStateTypeAccepted()->whereTypeUser((array)$params);
                });

            });
            /*QuotationPayment*/
            $query
                ->OrWhereHas('quo_payment', function ($q) use ($params) {
                    if ($params->date_start) {
                        $q->where('date_of_payment', '>=', $params->date_start);
                    }
                    if ($params->date_end) {
                        $q->where('date_of_payment', '<=', $params->date_end);
                    }
                    // $q->whereBetween('date_of_payment', [$params->date_start, $params->date_end])
                    $q->whereHas('associated_record_payment', function ($p) use ($params) {
                        $p->whereStateTypeAccepted()->whereTypeUser((array)$params)
                            ->whereNotChanged();
                    });

                });
            /*ContractPayment*/
            $query
                ->OrWhereHas('con_payment', function ($q) use ($params) {
                    if ($params->date_start) {
                        $q->where('date_of_payment', '>=', $params->date_start);
                    }
                    if ($params->date_end) {
                        $q->where('date_of_payment', '<=', $params->date_end);
                    }
                    // $q->whereBetween('date_of_payment', [$params->date_start, $params->date_end])
                    $q->whereHas('associated_record_payment', function ($p) use ($params){
                        $p->whereStateTypeAccepted()->whereTypeUser((array)$params)
                            ->whereNotChanged();
                    });

                });
            /* IncomePayment */
            $query
                ->OrWhereHas('inc_payment', function ($q) use ($params) {
                    if ($params->date_start) {
                        $q->where('date_of_payment', '>=', $params->date_start);
                    }
                    if ($params->date_end) {
                        $q->where('date_of_payment', '<=', $params->date_end);
                    }
                    // $q->whereBetween('date_of_payment', [$params->date_start, $params->date_end])
                    $q->whereHas('associated_record_payment', function ($p) use ($params){
                        $p->whereStateTypeAccepted()->whereTypeUser((array)$params);
                    });

                });
            /* BankLoanPayment */
            $query
                ->OrWhereHas('bank_loan_payment', function ($q) use ($params) {
                    if ($params->date_start) {
                        $q->where('date_of_payment', '>=', $params->date_start);
                    }
                    if ($params->date_end) {
                        $q->where('date_of_payment', '<=', $params->date_end);
                    }
                    // $q->whereBetween('date_of_payment', [$params->date_start, $params->date_end])
                    $q->whereHas('associated_record_payment', function ($p) use ($params) {
                          $p->whereStateTypeAccepted()
                            ->whereTypeUser((array)$params)
                        ;
                    });

                });
            /* BankLoan @todo no muestra el total de credito abonado*/
            /*
            $query
                ->OrWhereHas('bank_loan', function ($q) use ($params) {
                    if ($params->date_start) {
                        $q->where('date_of_issue', '>=', $params->date_start);
                    }
                    if ($params->date_end) {
                        $q->where('date_of_issue', '<=', $params->date_end);
                    }
                    $q->whereStateTypeAccepted()
                        ->whereTypeUser();

                });
            */
            /*CashTransaction*/
            $query
                ->OrWhereHas('cas_transaction', function ($q) use ($params) {
                    if ($params->date_start) {
                        $q->where('date', '>=', $params->date_start);
                    }
                    if ($params->date_end) {
                        $q->where('date', '<=', $params->date_end);
                    }

                    // $q->whereBetween('date', [$params->date_start, $params->date_end]);
                });
            /* TechnicalServicePayment */
            $query
                ->OrWhereHas('tec_serv_payment', function ($q) use ($params) {
                    if ($params->date_start) {
                        $q->where('date_of_payment', '>=', $params->date_start);
                    }
                    if ($params->date_end) {
                        $q->where('date_of_payment', '<=', $params->date_end);
                    }
                    // $q->whereBetween('date_of_payment', [$params->date_start, $params->date_end])
                    $q->whereHas('associated_record_payment', function ($p) use ($params) {
                        $p->whereTypeUser((array)$params);
                    });

                });
            /** Transferencias entre cuentas/caja */
            $query->OrWhereHas('transfers_accounts', function (Builder $q) use ($params) {
                if ($params->date_start) {
                    $date_start = Carbon::createFromFormat('Y-m-d',$params->date_start );
                    $q->where('created_at', '>=', $date_start->setTime(0,0,0));
                }
                if ($params->date_end) {
                    $date_end = Carbon::createFromFormat('Y-m-d',$params->date_end );
                    $q->where('created_at', '<=', $date_end->setTime(23,59,59));
                }
            });

            $query->orWhere(function ($q) use ($params) {
                $q->where('payment_type', HotelRentItemPayment::class);
                if ($params->date_start) $q->where('report_context->date', '>=', $params->date_start);
                if ($params->date_end) $q->where('report_context->date', '<=', $params->date_end);
                $userId = $params->user_id ?? (auth()->user()?->type === 'seller' ? auth()->id() : null);
                if ($userId) $q->where('user_id', $userId);
            });
            if ($includeCommissions) {
                $eligible = self::query()->whereFilterPaymentType($params, false)->select('id');
                $query->orWhereHasMorph('payment', [PaymentCommission::class], function ($q) use ($eligible) {
                    $q->whereIn('source_global_payment_id', $eligible);
                });
            }
            return $query;
        }



        /**
         * 
         * Filtros/Queries para mejorar rendimiento
         * 
         * Usado para reporte de pagos
         * @todo aplicar filtros/consultas para otros reportes
         * 
         * @param Builder $query
         * @return Builder
         */
        public function scopeApplyFiltersForPerformance(Builder $query)
        {
            return $query->with([
                'payment' => function ($q){
                    $q->filterRelationsPayments()
                        ->with(['associated_record_payment' => function($query){
                            $query->filterRelationsGlobalPayment();
                        }]);
                },
                'user' => function($q){
                    $q->select('id', 'name')->whereFilterWithOutRelations();
                },
                'destination' => function($q){
                    $q->withBankIfExist();
                },
            ]);
        }


        
        /**
         * 
         * Filtros para reporte de pagos
         * @todo aplicar filtros de applyFiltersForPerformance para otros reportes (rendimiento)
         * 
         * @param Builder $query
         * @param object $params
         *
         * @return Builder
         */
        public function scopeWhereFilterReportPayments(Builder $query, $params)
        {
            // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
            $query->with(['payment','user','destination'])->where('report_context->version',2)->whereNull('report_context->reversal');
            if ($params->date_start) $query->where('report_context->date','>=',$params->date_start);
            if ($params->date_end) $query->where('report_context->date','<=',$params->date_end);
            $userId=$params->user_id ?? (auth()->user()?->type === 'seller' ? auth()->id() : null);
            if ($userId) $query->where('user_id',$userId);
            return $query;
            // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
        }


        
        /**
         * 
         * Obtener descripción del destino
         *
         * @return string
         */
        public function getDestinationDescriptionPayment()
        {

            if ($this->destination_type === Cash::class) return 'CAJA GENERAL';

            $bank_description = $this->destination->bank->description ?? null;
            $full_description = "";

            if($bank_description) $full_description .= $bank_description;
            

            return $full_description;

        }

        
        /**
         * @return BelongsTo
         */
        public function user()
        {
            return $this->belongsTo(User::class);
        }

        /**
         * @param Builder $query
         * @param         $payment_type
         *
         * @return Builder
         */
        public function scopeWhereDefinePaymentType(Builder $query, $payment_type)
        {

            if ($payment_type === IncomePayment::class) {
                return $query->whereIn('payment_type', [CashTransaction::class, $payment_type]);
            }

            return $query->wherePaymentType($payment_type);

        }

        
        /**
         * 
         * Filtro para reporte de pagos en efectivo asociados a caja
         * 
         * @param Builder $query
         * @return Builder
         * 
         */
        public function scopeFiltersPaymentsAssociatedCash($query)
        {
            $query->with([
                    'payment' => function ($q){
                        $q->filterRelationsPayments()
                            ->with(['associated_record_payment' => function($query){
                                $query->filterRelationsGlobalPayment();
                            }]);
                    }
                ])
                ->whereHas('doc_payments', function ($q) {
                    $q->whereHas('associated_record_payment', function ($p) {
                        $p->whereStateTypeAccepted();
                    })
                    ->filterCashPaymentWithoutDestination();
                })
                ->orWhereHas('sln_payments', function ($q) {
                    $q->whereHas('associated_record_payment', function ($p) {
                        $p->whereStateTypeAccepted()
                            ->whereNotChanged();
                    })
                    ->filterCashPaymentWithoutDestination();
                });

            $query->orWhere(fn ($q)=>$q->whereCashDestination()->whereHas('note_refund',fn ($r)=>$r->whereNull('reversed_at')->whereCashPaymentMethodType()));
            return $this->includeCashChangeDisbursements($query);
        }

        
        /**
         * 
         * Filtrar destino caja
         *
         * @param  Builder $query
         * @return Builder
         */
        public function scopeWhereCashDestination($query)
        {
            return $query->where('destination_type', Cash::class);
        }
        
        
        /**
         * 
         * Filtros para reporte general de caja V2, asociado a pagos
         * 
         * @param Builder $query
         * @return Builder
         * 
         */
        public function scopeGeneralCashReportWithPayments($query)
        {
            $query->with([
                    'payment' => function ($q){
                        $q->filterRelationsPayments()
                            ->with(['associated_record_payment' => function($query){
                                $query->filterRelationsGlobalPayment();
                            }])
                            ;
                    }
                ])
                // ingresos
                ->whereHas('doc_payments', function ($q) {
                    $q->whereHas('associated_record_payment', function ($p) {
                        $p->whereStateTypeAccepted();
                    })
                    ->whereCashPaymentMethodType();
                })
                ->orWhereHas('sln_payments', function ($q) {
                    $q->whereHas('associated_record_payment', function ($p) {
                        $p->whereStateTypeAccepted()
                            ->whereNotChanged();
                    })
                    ->whereCashPaymentMethodType();
                })
                ->orWhereHas('quo_payment', function ($q) {
                    
                    $q->whereHas('associated_record_payment', function ($p) {
                        $p->whereStateTypeAccepted()
                            ->whereNotHasDocuments();
                    })
                    ->whereCashPaymentMethodType();
                })
                ->orWhereHas('tec_serv_payment', function ($q) {
                    $q->whereHas('associated_record_payment', function ($p) {
                        $p->whereNotHasDocuments();
                    })
                    ->whereCashPaymentMethodType();
                })
                ->orWhereHas('hotel_rent_item_payment', function ($q) {
                    $q->whereHas('associated_record_payment')
                        ->whereCashPaymentMethodType();
                })
                // ingresos

                // egresos
                ->orWhereHas('pur_payment', function ($q) {
                    $q->whereHas('associated_record_payment', function ($p) {
                        $p->whereStateTypeAccepted();
                    })
                    ->whereCashPaymentMethodType();
                })
                ->orWhereHas('exp_payment', function ($q) {
                    $q->whereHas('associated_record_payment', function ($p) {
                        $p->whereStateTypeAccepted();
                    });
                })
                // egresos
                ->whereCashDestination();

            $query->orWhere(fn ($q)=>$q->whereCashDestination()->whereHas('note_refund',fn ($r)=>$r->whereNull('reversed_at')->whereCashPaymentMethodType()));
            return $this->includeCashChangeDisbursements($query);
        }


        /**
         * 
         * Filtros/Queries para mejorar rendimiento cuando se accede a los pagos asociados y documentos
         * 
         * @param Builder $query
         * @return Builder
         */
        public function scopeApplyFiltersPerformancePayments(Builder $query)
        {
            return $query->with([
                'payment' => function ($q){
                    $q->filterRelationsPayments()
                        ->with(['associated_record_payment' => function($query){
                            $query->filterRelationsGlobalPayment();
                        }]);
                }
            ]);
        }


        /**
         * 
         * Filtro para reporte excel de pagos en efectivo con destino caja
         *
         * @param  Builder $query
         * @return Builder
         */
        public function scopeGetDataCashPaymentReport($query)
        {
            return $query->getCashPayments();
        }


        /**
         * 
         * Filtro para reporte de pagos en efectivo
         * 
         * @param Builder $query
         * @return Builder
         * 
         */
        public function scopeGetCashPayments($query)
        {
            $query->applyFiltersPerformancePayments()
                    // ingresos
                    ->whereHas('doc_payments', function ($payment) {
                        $payment->filterCashPaymentWithDocument();
                    })
                    ->orWhereHas('sln_payments', function ($payment) {
                        $payment->filterCashPaymentWithDocument();
                    })
                    ->orWhereHas('quo_payment', function ($payment) {
                        $payment->filterCashPaymentWithDocument();
                    })
                    ->orWhereHas('tec_serv_payment', function ($payment) {
                        $payment->filterCashPaymentWithDocument();
                    })
                    ->orWhereHas('inc_payment', function ($payment) {
                        $payment->filterCashPaymentWithDocument();
                    })
                    // ingresos

                    // egresos
                    ->orWhereHas('pur_payment', function ($payment) {
                        $payment->filterCashPaymentWithDocument();
                    })

                    ->orWhereHas('exp_payment', function ($payment) {
                        $payment->filterCashPaymentWithDocument();
                    });
                    // egresos

            $query->orWhere(fn ($q)=>$q->whereCashDestination()->whereHas('note_refund',fn ($r)=>$r->whereNull('reversed_at')->whereCashPaymentMethodType()));
            return $this->includeCashChangeDisbursements($query);
        }



        /**
         * 
         * Filtro para reporte de ingresos con destino caja - condicion de pago al contado
         *
         * @param  Builder $query
         * @return Builder
         */
        public function scopeGetDataIncomeSummaryPayment($query)
        {
            $query->applyFiltersPerformancePayments()
                        ->whereHas('doc_payments', function ($payment) {
                            $payment->destinationCashPaymentDocument();
                        })
                        ->orWhereHas('sln_payments', function ($payment) {
                            $payment->destinationCashPaymentDocument();
                        })->orWhere(fn ($q)=>$q->whereCashDestination()->whereHas('note_refund',fn ($r)=>$r->whereNull('reversed_at')->whereCashPaymentMethodType()));
            return $this->includeCashChangeDisbursements($query);
        }

    }
// ######## FIN MODALIDAD DE EMISIÓN FISCAL ########
