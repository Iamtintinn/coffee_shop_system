(function () {
    'use strict';

    var body = document.body;
    var sidebar = document.getElementById('sidebar');
    var overlay = document.querySelector('.app-shell-overlay');
    var closeButton = document.getElementById('appSidebarClose');
    var sidebarToggle = document.getElementById('sidebarToggle');
    var search = document.getElementById('appNavSearch');
    var nav = document.querySelector('.app-nav');
    var themeToggle = document.getElementById('appThemeToggle');
    var userMenu = document.querySelector('.app-user-menu');

    function applyStoredTheme() {
        try {
            var stored = localStorage.getItem('coffee-shop-theme');
            if (stored === 'dark') {
                body.classList.add('dark-mode');
            }
            if (stored === 'light') {
                body.classList.remove('dark-mode');
            }
        } catch (error) {
            return;
        }
    }

    function syncThemeButton() {
        if (themeToggle) {
            themeToggle.setAttribute('aria-pressed', body.classList.contains('dark-mode') ? 'true' : 'false');
        }
    }

    function closeSidebar() {
        if (!sidebar) {
            return;
        }
        sidebar.classList.remove('open');
    }

    function syncSidebarAria() {
        if (!sidebarToggle || !sidebar) {
            return;
        }
        var expanded = sidebar.classList.contains('open') || !body.classList.contains('sidebar-collapsed');
        sidebarToggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    }

    function filterNavigation() {
        if (!nav || !search) {
            return;
        }

        var query = search.value.trim().toLowerCase();
        var groups = nav.querySelectorAll('.app-nav-group');
        var links = nav.querySelectorAll('.app-nav-link:not(.app-nav-summary), .app-nav-submenu-link');
        var details = nav.querySelectorAll('.app-nav-details');

        links.forEach(function (link) {
            var match = query === '' || link.textContent.toLowerCase().indexOf(query) !== -1;
            link.hidden = !match;
            link.style.display = match ? '' : 'none';
        });

        details.forEach(function (item) {
            var summary = item.querySelector('.app-nav-summary');
            var summaryText = summary ? summary.textContent.toLowerCase() : '';
            var childLinks = Array.prototype.slice.call(item.querySelectorAll('.app-nav-submenu-link'));
            var childMatch = childLinks.some(function (link) {
                return !link.hidden;
            });
            var summaryMatch = query === '' || summaryText.indexOf(query) !== -1;

            if (query === '' || summaryMatch || childMatch) {
                item.hidden = false;
                if (query !== '' && summaryMatch) {
                    childLinks.forEach(function (link) {
                        link.hidden = false;
                        link.style.display = '';
                    });
                }
                if (query !== '' && (summaryMatch || childMatch)) {
                    item.open = true;
                }
            } else {
                item.hidden = true;
            }
        });

        groups.forEach(function (group) {
            if (!query) {
                group.hidden = false;
                return;
            }
            var visibleLinks = group.querySelectorAll('.app-nav-link:not([hidden]), .app-nav-submenu-link:not([hidden])');
            group.hidden = visibleLinks.length === 0;
        });
    }

    applyStoredTheme();
    syncThemeButton();
    syncSidebarAria();

    if (themeToggle) {
        themeToggle.addEventListener('click', function () {
            body.classList.toggle('dark-mode');
            syncThemeButton();
            try {
                localStorage.setItem('coffee-shop-theme', body.classList.contains('dark-mode') ? 'dark' : 'light');
            } catch (error) {
                return;
            }
        });
    }

    if (sidebarToggle && sidebar) {
        var observer = new MutationObserver(syncSidebarAria);
        observer.observe(sidebar, { attributes: true, attributeFilter: ['class'] });
        observer.observe(body, { attributes: true, attributeFilter: ['class'] });
    }

    if (overlay) {
        overlay.addEventListener('click', closeSidebar);
    }

    if (closeButton) {
        closeButton.addEventListener('click', closeSidebar);
    }

    if (sidebar) {
        sidebar.querySelectorAll('a').forEach(function (link) {
            link.addEventListener('click', function () {
                if (window.matchMedia('(max-width: 1024px)').matches) {
                    closeSidebar();
                }
            });
        });
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeSidebar();
            if (userMenu) {
                userMenu.open = false;
            }
            return;
        }

        if (event.key === '/' && search) {
            var tag = (document.activeElement && document.activeElement.tagName) || '';
            if (!/input|textarea|select/i.test(tag)) {
                event.preventDefault();
                search.focus();
            }
        }
    });

    if (search) {
        search.addEventListener('input', filterNavigation);
        search.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                search.value = '';
                filterNavigation();
                search.blur();
            }
        });
    }

    if (userMenu) {
        document.addEventListener('click', function (event) {
            if (!userMenu.contains(event.target)) {
                userMenu.open = false;
            }
        });
    }
})();
