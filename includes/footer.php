</main>
</div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const pageSize = 10;
    const tables = document.querySelectorAll('main table');

    tables.forEach((table, tableIndex) => {
        if (table.closest('.no-pagination, [data-no-pagination], .print-only')) return;
        const tbody = table.tBodies[0];
        if (!tbody) return;

        const rows = Array.from(tbody.rows);
        if (rows.length <= pageSize) return;

        let currentPage = 1;
        const totalPages = Math.ceil(rows.length / pageSize);
        const wrapper = document.createElement('div');
        wrapper.className = 'flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 px-4 py-3 text-sm';
        wrapper.setAttribute('aria-label', 'Navigasi halaman tabel');
        const info = document.createElement('p');
        info.className = 'text-slate-500';
        const controls = document.createElement('div');
        controls.className = 'flex items-center gap-2';

        const previous = document.createElement('button');
        previous.type = 'button';
        previous.textContent = 'Sebelumnya';
        previous.className = 'rounded-lg border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40';

        const next = document.createElement('button');
        next.type = 'button';
        next.textContent = 'Berikutnya';
        next.className = previous.className;

        const pageLabel = document.createElement('span');
        pageLabel.className = 'min-w-20 text-center text-slate-600';

        const render = () => {
            const start = (currentPage - 1) * pageSize;
            rows.forEach((row, index) => {
                row.hidden = index < start || index >= start + pageSize;
            });
            info.textContent = 'Menampilkan ' + (start + 1) + '–' + Math.min(start + pageSize, rows.length) + ' dari ' + rows.length + ' data';
            pageLabel.textContent = 'Halaman ' + currentPage + ' / ' + totalPages;
            previous.disabled = currentPage === 1;
            next.disabled = currentPage === totalPages;
        };

        previous.addEventListener('click', () => { if (currentPage > 1) { currentPage--; render(); } });
        next.addEventListener('click', () => { if (currentPage < totalPages) { currentPage++; render(); } });
        controls.append(previous, pageLabel, next);
        wrapper.append(info, controls);
        table.parentElement.insertAdjacentElement('afterend', wrapper);
        render();
    });
});
</script>
</body>
</html>
