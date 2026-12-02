/* Browser regression fixture: serve the repository and open document-preview.html. */
(async function () {
    'use strict';
    const result = document.getElementById('result');
    const pages = document.querySelector('.document-preview-pages');
    const paper = pages.querySelector('.document-paper');
    const viewport = pages.parentElement;
    const settle = () => new Promise(resolve => setTimeout(resolve, 150));
    const check = (condition, label) => { if (!condition) throw new Error(label); };
    try {
        paper.innerHTML = '<div data-block-index="0"><h1>Heading</h1></div>'
            + '<div data-block-index="1"><h2>Items</h2><table><thead><tr><th data-column-id="name">Name</th></tr></thead><tbody>'
            + Array.from({length: 130}, (_, i) => '<tr><td>Row ' + i + '</td></tr>').join('')
            + '</tbody></table></div><div data-block-index="2">Last block</div>';
        await settle();
        const rows = paper.querySelectorAll('tbody tr');
        const first = rows[0].getBoundingClientRect();
        const last = rows[rows.length - 1].getBoundingClientRect();
        const pageWidth = paper.offsetWidth;
        check(pageWidth === 816 && paper.offsetHeight === 1056, 'letter dimensions');
        check(rows.length === 130 && paper.querySelectorAll('[data-block-index]').length === 3, 'all content and original editor nodes remain');
        check(last.left > first.left + pageWidth && pages.offsetWidth > pageWidth * 2, 'long table flows across pages');
        check(viewport.scrollWidth > viewport.clientWidth, 'narrow viewport scrolls horizontally');
        check(last.right <= pages.getBoundingClientRect().right, 'last row has a sheet');
        check(paper.querySelectorAll('[data-column-id]').length === 1, 'column drag handles are not duplicated');
        paper.innerHTML = '<div data-block-index="0">short</div>';
        await settle();
        check(pages.offsetWidth === pageWidth, 'replacement shrinks the sheet strip');
        paper.innerHTML = '<div data-block-index="0"><div class="document-element-layout" style="position:relative;height:1200px">'
            + '<span data-element-key="text" style="position:absolute;top:1100px">positioned end</span></div></div>'
            + '<div data-block-index="1" style="break-before:column">after break</div>'
            + '<div data-block-index="2"><img alt="example" src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%22100%22 height=%22100%22%3E%3C/svg%3E"></div>';
        await settle();
        const area = paper.querySelector('.document-element-layout');
        const end = paper.querySelector('[data-element-key]').getBoundingClientRect();
        check(parseFloat(getComputedStyle(area).height) === 1200 && end.right <= pages.getBoundingClientRect().right, 'oversized positioned content remains visible');
        check(paper.querySelector('[data-block-index="1"]').getBoundingClientRect().left > paper.getBoundingClientRect().left + pageWidth, 'explicit column break honored');
        check(paper.querySelector('img').complete && paper.querySelector('img').naturalWidth === 100, 'image loaded');
        result.textContent = 'PASS: document preview browser regression';
        document.title = 'PASS';
    } catch (error) {
        result.textContent = 'FAIL: ' + error.message;
        document.title = 'FAIL';
        throw error;
    }
}());
