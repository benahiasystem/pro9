<ul class="account-menu-actions list-unstyled" aria-label="Acciones de cuenta">
    @if(in_array('cuenta', $vc_modules) && in_array('account_users_list', $vc_module_levels))
        <li>
            <a class="dropdown-item" href="{{ route('tenant.payment.index') }}">
                <svg aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M5 21v-16a2 2 0 0 1 2 -2h10a2 2 0 0 1 2 2v16l-3 -2l-2 2l-2 -2l-2 2l-2 -2l-3 2" />
                    <path d="M14.8 8a2 2 0 0 0 -1.8 -1h-2a2 2 0 1 0 0 4h2a2 2 0 1 1 0 4h-2a2 2 0 0 1 -1.8 -1" />
                    <path d="M12 6v10" />
                </svg>
                <span>Mis Pagos</span>
            </a>
        </li>
    @endif
    @if(in_array('configuration', $vc_modules) && in_array('configuration_visual', $vc_module_levels))
    <li>
        <a class="dropdown-item style-switcher-open" href="#">
            <svg aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M5 5a2 2 0 0 1 2 -2h10a2 2 0 0 1 2 2v2a2 2 0 0 1 -2 2h-10a2 2 0 0 1 -2 -2l0 -2" />
                <path d="M19 6h1a2 2 0 0 1 2 2a5 5 0 0 1 -5 5l-5 0v2" />
                <path d="M10 16a1 1 0 0 1 1 -1h2a1 1 0 0 1 1 1v4a1 1 0 0 1 -1 1h-2a1 1 0 0 1 -1 -1l0 -4" />
            </svg>
            <span>Estilos y temas</span>
        </a>
    </li>
    @endif
    @if(in_array('cash', $vc_module_levels))
        <tenant-header-close-cash variant="desktop"></tenant-header-close-cash>
    @endif
</ul>
