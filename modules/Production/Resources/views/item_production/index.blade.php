@extends('tenant.layouts.app')

@section('content')
    <tenant-item-sets-index class="tenant-table-card table-icon--packages"
        :type-user="{{json_encode(Auth::user()->type)}}"
        :configuration="{{\App\Models\Tenant\Configuration::getPublicConfig()}}"
    >
        <template slot="table-heading">Productos compuestos</template>
    </tenant-item-sets-index>
@endsection
