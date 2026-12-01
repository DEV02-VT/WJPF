// Also called by event_map.js
function show_save_the_date(id)
{
	const data = JSON.parse(document.getElementById('save_the_date_data').textContent)[String(id)];
	if (!data)
		return;

	// The values are text, never markup.
	document.getElementById('saveTheDateTitle').textContent = data.title;
	for (const [key, cell] of [['date', 'saveTheDateDate'], ['location', 'saveTheDateLocation'], ['organizer', 'saveTheDateOrganizer']])
	{
		const element = document.getElementById(cell);
		element.textContent = data[key];
		element.parentElement.classList.toggle('d-none', data[key] === '');
	}
	bootstrap.Modal.getOrCreateInstance(document.getElementById('saveTheDateModal')).show();
}

$(document).on('click', '.show_save_the_date', function(event) {
	event.preventDefault();
	show_save_the_date($(this).data('id'));
});
