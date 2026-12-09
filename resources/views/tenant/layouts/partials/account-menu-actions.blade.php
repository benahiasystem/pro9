<ul class="account-menu-actions list-unstyled" aria-label="Acciones de cuenta">
    @if(in_array('cuenta', $vc_modules) && in_array('account_users_list', $vc_module_levels))
        <li>
            <a class="dropdown-item" href="{{ route('tenant.payment.index') }}">
                <i class="ti ti-receipt-dollar" aria-hidden="true"></i>
                <span>Mis Pagos</span>
            </a>
        </li>
    @endif
    <li>
        <a class="dropdown-item style-switcher-open" href="#">
            <i class="ti ti-paint" aria-hidden="true"></i>
            <span>Estilos y temas</span>
        </a>
    </li>
    @if(in_array('cash', $vc_module_levels))
        <tenant-header-close-cash variant="desktop"></tenant-header-close-cash>
    @endif
</ul>
