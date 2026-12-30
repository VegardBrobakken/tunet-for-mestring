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
