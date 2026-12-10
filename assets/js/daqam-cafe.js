/* Daqam Caffe — interaksi ringan: filter menu & navigasi aktif */
(function () {
    'use strict';

    // Filter kategori menu
    var buttons = document.querySelectorAll('.dq-filter button[data-filter]');
    var cards = document.querySelectorAll('.dq-menu-card[data-cat]');
    buttons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var filter = btn.dataset.filter;
            buttons.forEach(function (b) { b.classList.toggle('active', b === btn); });
            cards.forEach(function (card) {
                card.classList.toggle('is-hidden', filter !== 'all' && card.dataset.cat !== filter);
            });
        });
    });

    // Tandai tautan sub-navigasi yang sedang terlihat
    var links = Array.prototype.slice.call(document.querySelectorAll('.dq-subnav a[href^="#"]'));
    var sections = links.map(function (a) { return document.querySelector(a.getAttribute('href')); }).filter(Boolean);
    if ('IntersectionObserver' in window && sections.length) {
        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) return;
                links.forEach(function (a) {
                    a.classList.toggle('active', a.getAttribute('href') === '#' + entry.target.id);
                });
            });
        }, { rootMargin: '-30% 0px -60% 0px' });
        sections.forEach(function (s) { observer.observe(s); });
    }
})();
