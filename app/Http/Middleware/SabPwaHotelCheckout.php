<?php

namespace App\Http\Middleware;

use App\Models\Tenant\SaleNote;
use Illuminate\Http\Request;
use Modules\Hotel\Models\HotelRent;

final class SabPwaHotelCheckout
{
    public static function handle(Request $request, callable $next)
    {
        $branch = $request->user('web')->establishment_id;
        $request->attributes->set('sabHotelBranch', $branch);
        abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $request->route('id')), 404);
        $rent = HotelRent::where('establishment_id', $branch)->findOrFail($request->route('id'));
        abort_unless($rent->room->establishment_id === $branch, 403);

        if ($request->isMethod('POST')) {
            abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles()
                && !array_diff(array_keys($request->all()), ['document', 'arrears', 'operation_key']), 422);
            $request->validate([
                'operation_key' => 'required|uuid', 'document' => 'required|array',
                'document.document_type_id' => 'required|string|in:80',
                'arrears' => 'required|numeric|in:0', 'document.payments' => 'required|array|size:1',
                'document.payments.0.payment_method_type_id' => 'required|string|in:01',
                'document.payments.0.payment_destination_id' => 'required|in:cash',
            ]);
            $data = $request->input('document');
            abort_unless(($data['hotel_rent_id'] ?? null) === $rent->id && ($data['customer_id'] ?? null) === $rent->customer_id, 403);
            abort_unless(($data['currency_type_id'] ?? null) === $rent->getDefaultCurrency()
                && ($data['source_module'] ?? null) === 'HOTEL', 403);
            // El checkout original usa un único cobro al contado y omite estos indicadores del formulario de notas.
            abort_if(!in_array($data['payments'][0]['igtf_status'] ?? null, [null, 'not_applicable'], true) || !empty($data['payments'][0]['document_id']), 422, 'Cobro incompatible con la estancia.');
            abort_unless(($data['number'] ?? null) === '#', 403);
            abort_if(!empty($data['dispatch_id']) || !empty($data['dispatch']) || !empty($data['is_receivable']), 403);
            unset($data['payments'][0]['igtf_status'], $data['number'], $data['customer'], $data['dispatch_id'], $data['dispatch'], $data['is_receivable']);
            $data['due_date'] = $data['date_of_due'] ?? $data['date_of_issue'] ?? null;
            $data['payment_condition_id'] = '01';
            $data['paid'] = true;
            $data['payments'][0]['payment_received'] = true;
            $note = $request->duplicate();
            $note->setJson(new \Symfony\Component\HttpFoundation\InputBag($data));
            $note->replace($data);
            SabPwaSaleNotes::validateCashSale($note, true);
            $request->merge(['document' => $note->all() + ['document_type_id' => '80']]);
            $request->attributes->set('sabPwaCashNote', true);
        }

        $response = $next($request);
        if ($response->isSuccessful()) {
            $result = $response->getData(true);
            if (!empty($result['found'])) {
                abort_unless($result['data']['document_type_id'] === '80'
                    && SaleNote::where('hotel_rent_id', $rent->id)->where('source_module', 'HOTEL')
                        ->where('user_id', $request->user('web')->id)->where('establishment_id', $branch)
                        ->whereKey($result['data']['id'])->exists(), 403);
                $stay = $result['currentRent'];
                $result['currentRent'] = array_intersect_key($stay, array_flip([
                    'id', 'status', 'payment_status', 'input_date', 'input_time', 'output_date', 'output_time',
                    'customer_id', 'hotel_room_id', 'establishment_id', 'items',
                ]));
                $result['currentRent']['customer'] = array_intersect_key($stay['customer'], array_flip(['name', 'number', 'formatted_number']));
                $result['currentRent']['room'] = array_intersect_key($stay['room'], array_flip(['id', 'name', 'status']));
                $response->setData($result);
            }
        }
        return $response;
    }
}
