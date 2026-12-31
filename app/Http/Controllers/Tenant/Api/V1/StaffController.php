<?php

namespace App\Http\Controllers\Tenant\Api\V1;

use App\Models\Tenant\User;
use Illuminate\Http\Request;

final class StaffController extends Endpoint
{
    public function rename(Request $request, int $id): array
    {
        $seller = User::where('type', 'seller')->where('establishment_id', $request->user()->establishment_id)
            ->lockForUpdate()->findOrFail($id);
        abort_if($seller->id === 1 || $seller->id === $request->user()->id, 403);
        $seller->name = $request->input('name').($seller->active ? '' : ' '.User::TEXT_INACTIVE_USER);
        $seller->save();

        return ['success'=>true, 'data'=>['id'=>$seller->id, 'name'=>$seller->name]];
    }
}
