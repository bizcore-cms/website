(() => {
    const body = document.body;
    const appearance = document.querySelector('#appearance');
    const search = document.querySelector('#file-search');
    const fileRows = [...document.querySelectorAll('#file-list tr')];
    const emptySearch = document.querySelector('#empty-search');
    const popover = document.querySelector('#notification-popover');
    const notificationButton = document.querySelector('[data-notifications]');
    const menuButton = document.querySelector('[data-open-menu]');
    const toastRegion = document.querySelector('#toast-region');
    const assistantDrawer = document.querySelector('#assistant-drawer');

    const setTheme = (value) => {
        const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
        const isDark = value === 'dark' || (value === 'system' && prefersDark);
        body.dataset.theme = isDark ? 'dark' : 'light';
    };

    const savedAppearance = localStorage.getItem('bizcore-appearance') || 'light';
    appearance.value = ['light', 'dark', 'system'].includes(savedAppearance) ? savedAppearance : 'light';
    setTheme(appearance.value);

    appearance.addEventListener('change', () => {
        localStorage.setItem('bizcore-appearance', appearance.value);
        setTheme(appearance.value);
    });

    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
        if (appearance.value === 'system') setTheme('system');
    });

    search.addEventListener('input', () => {
        const query = search.value.trim().toLowerCase();
        let visibleCount = 0;
        fileRows.forEach((row) => {
            const matches = row.dataset.searchable.includes(query);
            row.hidden = !matches;
            if (matches) visibleCount += 1;
        });
        emptySearch.hidden = visibleCount > 0;
    });

    document.addEventListener('keydown', (event) => {
        if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            search.focus();
        }
        if (event.key === 'Escape') {
            popover.hidden = true;
            notificationButton.setAttribute('aria-expanded', 'false');
            closeMenu();
            closeAssistant();
        }
        if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'n' && body.classList.contains('assistant-open')) {
            event.preventDefault();
            showToast('Project creation needs the BIZCORE backend, which isn’t connected in this preview.');
        }
    });

    const closeMenu = () => {
        body.classList.remove('menu-open');
        menuButton.setAttribute('aria-expanded', 'false');
    };

    const closeAssistant = () => {
        body.classList.remove('assistant-open');
        assistantDrawer.hidden = true;
        document.querySelectorAll('.nav-item[data-section="Assistant"]').forEach((item) => {
            item.classList.remove('is-active');
            item.removeAttribute('aria-current');
            item.setAttribute('aria-expanded', 'false');
        });
    };

    menuButton.addEventListener('click', () => {
        const isOpen = body.classList.toggle('menu-open');
        menuButton.setAttribute('aria-expanded', String(isOpen));
    });

    document.querySelectorAll('[data-close-menu]').forEach((element) => {
        element.addEventListener('click', closeMenu);
    });
    document.querySelector('[data-close-assistant]').addEventListener('click', closeAssistant);

    notificationButton.addEventListener('click', () => {
        const isOpen = popover.hidden;
        popover.hidden = !isOpen;
        notificationButton.setAttribute('aria-expanded', String(isOpen));
    });

    let toastTimer;
    const showToast = (message) => {
        const toast = document.createElement('div');
        toast.className = 'toast';
        toast.textContent = message;
        toastRegion.replaceChildren(toast);
        window.clearTimeout(toastTimer);
        toastTimer = window.setTimeout(() => toast.remove(), 3600);
    };

    document.addEventListener('click', (event) => {
        const target = event.target.closest('[data-section], [data-action], [data-app], [data-project]');
        if (!target) return;

        if (target.dataset.section === 'Assistant') {
            body.classList.add('assistant-open');
            assistantDrawer.hidden = false;
            document.querySelectorAll('.nav-item[data-section]').forEach((item) => {
                const isAssistant = item === target;
                item.classList.toggle('is-active', isAssistant);
                if (isAssistant) item.setAttribute('aria-current', 'page');
                else item.removeAttribute('aria-current');
                if (isAssistant) item.setAttribute('aria-expanded', 'true');
            });
            closeMenu();
            return;
        }

        if (target.dataset.section === 'Dashboard') {
            closeAssistant();
            document.querySelectorAll('.nav-item[data-section]').forEach((item) => {
                item.classList.toggle('is-active', item === target);
                if (item === target) item.setAttribute('aria-current', 'page');
                else item.removeAttribute('aria-current');
            });
            closeMenu();
            return;
        }

        const section = target.dataset.section;
        if (section) {
            closeAssistant();
            showToast(`${section} isn’t part of this dashboard preview yet.`);
            closeMenu();
            return;
        }

        if (target.dataset.project) {
            document.querySelectorAll('[data-project]').forEach((project) => {
                const isSelected = project === target;
                project.classList.toggle('is-selected', isSelected);
                if (isSelected) project.setAttribute('aria-current', 'page');
                else project.removeAttribute('aria-current');
            });
            showToast(`${target.dataset.project} is sample project data and can’t be opened yet.`);
            return;
        }

        const app = target.dataset.app;
        if (app) {
            showToast(`${app} is shown as a preview shortcut; the app isn’t connected yet.`);
            return;
        }

        const messages = {
            create: 'File creation and uploads need the BIZCORE backend, which isn’t connected in this preview.',
            'new-project': 'Project creation needs the BIZCORE backend, which isn’t connected in this preview.',
            upgrade: 'Membership plans and checkout will be available when billing is configured.',
            help: 'The help center will be available in a later preview.',
            support: 'Support messaging isn’t connected in this preview.',
            profile: 'Account settings aren’t connected in this preview.',
            'file-options': 'File actions need connected storage and aren’t available in this preview.',
            calendar: 'Calendar events are sample data; calendar actions aren’t connected yet.',
        };
        if (target.dataset.action in messages) showToast(messages[target.dataset.action]);
    });
})();
