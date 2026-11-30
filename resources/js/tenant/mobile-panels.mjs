export function setupMobilePanels(document, mobile) {
    const root = document.documentElement;
    if (!root.classList.contains('tenant-app-layout')) return;

    const panels = [...document.querySelectorAll('[data-mobile-panel]')].map(trigger => ({
        trigger,
        content: document.getElementById(trigger.getAttribute('aria-controls')),
        className: trigger.dataset.mobilePanel === 'modules'
            ? 'sidebar-left-opened'
            : 'options-user-mobile-opened'
    }));
    let active = null;

    function show(next, restoreFocus = false) {
        const previous = active;
        active = next;
        for (const panel of panels) {
            const open = panel === active;
            panel.trigger.setAttribute('aria-expanded', String(open));
            root.classList.toggle(panel.className, open);
            panel.content.inert = mobile.matches && !open;
        }

        document.dispatchEvent(new Event('tenant-mobile-panel-change'));
        if (active) {
            active.content.querySelector('[data-mobile-close]').focus({ preventScroll: true });
        } else if (restoreFocus && previous && mobile.matches) {
            previous.trigger.focus({ preventScroll: true });
        }
    }

    for (const panel of panels) {
        panel.trigger.addEventListener('click', () => {
            if (mobile.matches) show(active === panel ? null : panel, true);
        });
        panel.content.querySelector('[data-mobile-close]').addEventListener('click', () => show(null, true));
    }

    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !event.defaultPrevented && active?.content.contains(event.target)) {
            event.preventDefault();
            show(null, true);
        }
    });

    mobile.addEventListener('change', () => show(null));
    show(null);
}
