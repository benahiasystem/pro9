<?php

namespace Modules\Report\Exports;

use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\Exportable;
use App\Support\Exact\SalesReportProjection;

class SaleConsolidatedTotalExport implements FromView, \Maatwebsite\Excel\Concerns\WithEvents
{
    // ######## INICIO CALCULOS EXACTOS SAB ########
    protected $records;
    protected $company;
    protected $establishment;
    protected $params;
    // ######## FIN CALCULOS EXACTOS SAB ########

    use Exportable;
    
    public function records($records) {
        $this->records = $records;
        
        return $this;
    }
    
    public function company($company) {
        $this->company = $company;
        
        return $this;
    }
    
    public function establishment($establishment) {
        $this->establishment = $establishment;
        
        return $this;
    }
    
    public function params($params) {
        $this->params = $params;
        
        return $this;
    }

    public function view(): View {
        [$records, $summary] = SalesReportProjection::prepare($this->records);
        return view('report::sales_consolidated.report_excel_totals', [
            'records'=>$records,
            'reportSummary'=>$summary,
            'company' => $this->company,
            'establishment'=>$this->establishment,
            'params'=>$this->params
        ]);
    }

    // ######## INICIO CALCULOS EXACTOS SAB ########
    public function registerEvents(): array
    {
        return [\Maatwebsite\Excel\Events\AfterSheet::class=>function ($event) {
            SalesReportSheet::format($event->sheet->getDelegate(), count($this->records));
            \App\Support\Exact\FractionSheet::append($event->sheet->getDelegate(), $this->records,
                array_merge(['quantity', 'total_sale', 'total_ves', 'total_usd'], \App\Support\Exact\HeaderAllocation::FIELDS, \App\Support\Exact\SalesConsolidated::METRICS));
            \App\Support\Exact\FractionSheet::appendEntries($event->sheet->getDelegate(), (function () {
                foreach ($this->records as $row) {
                    foreach (['average_price', 'sales_share'] as $field) {
                        if (isset($row[$field])) yield ['id'=>$row['report_key'], 'field'=>$field,
                            'value'=>\App\Support\Exact\Decimal::readRequired($row, $field)];
                    }
                }
            })());
        }];
    }
    // ######## FIN CALCULOS EXACTOS SAB ########

}
