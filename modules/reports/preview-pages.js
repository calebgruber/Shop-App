/* Keep one live document DOM: the browser flows it through letter-sized columns. */
(function () {
    'use strict';
    function setup(pages) {
        let frame = 0;
        const observer = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(schedule);
        function refresh() {
            frame = 0;
            const paper = pages.querySelector('.document-paper');
            if (!paper) return;
            const style = getComputedStyle(pages);
            const gap = parseFloat(style.getPropertyValue('--sheet-gap')) || 0;
            const width = paper.getBoundingClientRect().width;
            if (!width) return;
            const count = Math.max(1, Math.ceil((paper.scrollWidth - paper.clientWidth - 1) / (width + gap)) + 1);
            pages.style.setProperty('--preview-width', (count * width + (count - 1) * gap) + 'px');
        }
        function schedule() {
            if (!frame) frame = requestAnimationFrame(refresh);
        }
        function observeContent() {
            if (observer) observer.disconnect();
            const paper = pages.querySelector('.document-paper');
            if (paper && observer) {
                observer.observe(paper);
                Array.from(paper.children).forEach(child => observer.observe(child));
            }
            schedule();
        }
        new MutationObserver(observeContent).observe(pages, {childList: true, subtree: true, characterData: true});
        pages.addEventListener('load', schedule, true);
        window.addEventListener('resize', schedule);
        if (document.fonts) document.fonts.ready.then(schedule);
        pages.addEventListener('document-preview-refresh', refresh);
        observeContent();
    }
    function init() {
        document.querySelectorAll('.document-preview-pages').forEach(setup);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
}());
