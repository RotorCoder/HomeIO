// js/data-table.js - The data table behind a graph, in a popup of its own: the pages with a graph show only the graph
// and a Table button (sensor history, Sensor Data, a plug's loads and pump runs), or the graph and an Events button (a sump pump's Activity). The table stays in its page, hidden
// (.data-table-source), and is moved into the popup while that's open, so whatever keeps it up to date still finds it.
//   dataTableButton(title, id) - the button; id: the table's box, or none for the element right after the button
//   label, icon: the button's, when it isn't a table
function dataTableButton(title, id = '', label = 'Table', icon = 'fa-table') {
    return `<button type="button" class="data-table-btn" data-title="${escapeHtml(title)}" data-source="${escapeHtml(id)}" data-icon="${icon}"
                    data-onclick="showDataTable(this)"><i class="fas ${icon}"></i> ${escapeHtml(label)}</button>`;
}

let dataTableHome = null;  // { source, marker }: the table on show and where it goes back to

function showDataTable(button) {
    const source = button.dataset.source ? document.getElementById(button.dataset.source) : button.nextElementSibling;
    if (!source) return;
    closeDataTable();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay data-table-popup';
    popup.id = 'data-table-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas ${button.dataset.icon}"></i> ${escapeHtml(button.dataset.title)}</h3>
                <button data-onclick="closeDataTable()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content"></div>
        </div>`;
    const marker = document.createComment('data table');
    source.replaceWith(marker);
    popup.querySelector('.popup-content').appendChild(source);
    dataTableHome = { source, marker };
    document.body.appendChild(popup);
    popup.style.display = 'block';
}

function closeDataTable() {
    // Back where it was (if its page was redrawn meanwhile, that has a table of its own)
    if (dataTableHome?.marker.isConnected) dataTableHome.marker.replaceWith(dataTableHome.source);
    dataTableHome = null;
    document.getElementById('data-table-popup')?.remove();
}
