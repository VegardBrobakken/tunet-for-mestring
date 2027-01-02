// Filters the list while typing. Runs in the browser, so searches never end up in server logs.
const search = document.getElementById('search');
const rows = [...document.querySelectorAll('tbody tr')];
search?.addEventListener('input', () => {
	const words = search.value.toLowerCase().split(/\s+/);
	let shown = 0;
	for (const row of rows) {
		const text = row.textContent.toLowerCase();
		row.hidden = !words.every((word) => text.includes(word));
		if (!row.hidden) shown++;
	}
	document.getElementById('count').textContent = shown;
	const empty = document.getElementById('empty');
	if (empty) empty.hidden = shown > 0;
});

// Sorts the list when a column header is clicked, and the other way when it is clicked again.
// The page arrives sorted by Innmeldt, newest first.
const order = new Intl.Collator('nb', { numeric: true }).compare;
for (const th of document.querySelectorAll('th')) {
	th.addEventListener('click', () => {
		const direction = th.ariaSort === 'ascending' ? 'descending' : 'ascending';
		document.querySelector('th[aria-sort]').removeAttribute('aria-sort');
		th.setAttribute('aria-sort', direction);
		const value = (row) => row.cells[th.cellIndex].dataset.sort ?? row.cells[th.cellIndex].textContent.trim();
		rows.sort((a, b) => {
			const [x, y] = [value(a), value(b)];
			// Empty cells stay at the bottom either way.
			if (!x || !y) return !x - !y;
			return direction === 'ascending' ? order(x, y) : order(y, x);
		});
		document.querySelector('tbody').append(...rows);
	});
}
