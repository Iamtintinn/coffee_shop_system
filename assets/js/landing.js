(function () {
    'use strict';

    var nav = document.getElementById('landingNav');
    var navToggle = document.getElementById('landingNavToggle');
    var navLinks = document.getElementById('landingNavLinks');
    var prefersReduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function closeMenu() {
        if (!navLinks || !navToggle) return;
        navLinks.classList.remove('is-open');
        navToggle.setAttribute('aria-expanded', 'false');
    }

    if (navToggle && navLinks) {
        navToggle.addEventListener('click', function () {
            var open = navLinks.classList.toggle('is-open');
            navToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });

        navLinks.addEventListener('click', function (event) {
            if (event.target.closest('a')) closeMenu();
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') closeMenu();
        });

        window.addEventListener('resize', function () {
            if (window.innerWidth > 860) closeMenu();
        });
    }

    function onScroll() {
        if (!nav) return;
        nav.classList.toggle('is-scrolled', window.scrollY > 10);
    }

    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });

    var revealItems = document.querySelectorAll('.landing-reveal');

    if (prefersReduced || !('IntersectionObserver' in window)) {
        revealItems.forEach(function (item) {
            item.classList.add('is-visible');
        });
        return;
    }

    var observer = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
            if (entry.isIntersecting) {
                entry.target.classList.add('is-visible');
                observer.unobserve(entry.target);
            }
        });
    }, { threshold: 0.12, rootMargin: '0px 0px -8% 0px' });

    revealItems.forEach(function (item) {
        observer.observe(item);
    });
})();