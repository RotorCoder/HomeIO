// js/icon-picker.js

// Searchable picker over the free solid Font Awesome icons, with the icons HomeIO draws itself (js/custom-icons.js)
// first, also under their own HomeIO category. The Font Awesome list (js/fa-icons.js) is only fetched the first time
// the picker opens.
let iconPickerTarget = null;
let iconListLoading = null;
let iconPickerSearchTimer = null;

function loadIconList() {
    if (!iconListLoading) {
        iconListLoading = new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = 'js/fa-icons.js?v=6.5.1';
            script.onload = resolve;
            script.onerror = () => {
                iconListLoading = null;
                reject(new Error('Could not load the icon list'));
            };
            document.head.appendChild(script);
        });
    }
    return iconListLoading;
}

async function openIconPicker(input) {
    if (!input) return;
    iconPickerTarget = input;

    const popup = document.getElementById('icon-picker-popup');
    const search = document.getElementById('icon-picker-search');
    search.value = '';
    document.getElementById('icon-picker-category').value = '';
    document.getElementById('icon-picker-count').textContent = 'Loading icons…';
    document.getElementById('icon-picker-grid').innerHTML = '';
    popup.style.display = 'block';

    try {
        await loadIconList();
        populateIconCategories();
        renderIconPicker();
        search.focus();
    } catch (error) {
        hideIconPicker();
        showError(error.message);
    }
}

function hideIconPicker() {
    document.getElementById('icon-picker-popup').style.display = 'none';
    iconPickerTarget = null;
}

function populateIconCategories() {
    const select = document.getElementById('icon-picker-category');
    if (select.options.length > 1) return;
    select.insertAdjacentHTML('beforeend', '<option value="homeio">HomeIO (drawn)</option>' + FA_ICON_CATEGORIES
        .map(([label], index) => `<option value="${index}">${escapeHtml(label)}</option>`)
        .join(''));
}

function renderIconPicker() {
    const query = document.getElementById('icon-picker-search').value.trim().toLowerCase();
    const category = document.getElementById('icon-picker-category').value;
    const current = (iconPickerTarget?.value || '').trim().replace(/^fa-/, '');

    // HomeIO's own icons: listed first, and on their own under the HomeIO category
    let custom = Object.entries(CUSTOM_ICONS).map(([name, icon]) => [name, `${icon.label} ${icon.terms}`]);
    let icons = category === 'homeio' ? [] : FA_ICONS;
    if (category !== '' && category !== 'homeio') {
        custom = [];
        const names = new Set(FA_ICON_CATEGORIES[category][1]);
        icons = icons.filter(([name]) => names.has(name));
    }
    if (query) {
        const words = query.split(/\s+/);
        icons = icons.filter(([, terms]) => words.every(word => terms.includes(word)));
        custom = custom.filter(([, terms]) => words.every(word => terms.includes(word)));
    }
    const total = icons.length + custom.length;

    document.getElementById('icon-picker-count').textContent =
        `${total} icon${total === 1 ? '' : 's'}`;
    // Rooms may have no icon (a room sharing a tab then leaves it to the other room's icon)
    const forRoom = iconPickerTarget && (iconPickerTarget.classList.contains('room-icon') || iconPickerTarget.id === 'new-room-icon');
    const noIcon = forRoom && !query && category === '' ? `
        <button type="button" class="icon-picker-item${current === 'none' ? ' selected' : ''}" data-icon="none" title="No icon">
            <i class="fa-solid fa-ban icon-none"></i>
            <span>No icon</span>
        </button>` : '';
    document.getElementById('icon-picker-grid').innerHTML = noIcon + custom.map(([name]) => `
        <button type="button" class="icon-picker-item${name === `fa-${current}` ? ' selected' : ''}" data-icon="${name}" title="${CUSTOM_ICONS[name].label}">
            ${customIconHtml(name, true)}
            <span>${CUSTOM_ICONS[name].label}</span>
        </button>`).join('') + icons.map(([name]) => `
        <button type="button" class="icon-picker-item${name === current ? ' selected' : ''}" data-icon="fa-${name}" title="${name}">
            <i class="fa-solid fa-${name}"></i>
            <span>${name}</span>
        </button>`).join('') || '<p class="icon-picker-empty">No icons match your search.</p>';
}

function chooseIcon(icon) {
    const input = iconPickerTarget;
    if (input) {
        input.value = icon;
        // Existing listeners update the preview on input; update it here too in case none is attached
        input.dispatchEvent(new Event('input', { bubbles: true }));
        setIconPreview(input.closest('.room-input-group')?.querySelector('.icon-preview i'), icon);
    }
    hideIconPicker();
}

document.addEventListener('DOMContentLoaded', () => {
    const search = document.getElementById('icon-picker-search');
    if (!search) return;

    search.addEventListener('input', () => {
        clearTimeout(iconPickerSearchTimer);
        iconPickerSearchTimer = setTimeout(renderIconPicker, 120);
    });
    document.getElementById('icon-picker-category').addEventListener('change', renderIconPicker);
    document.getElementById('icon-picker-grid').addEventListener('click', event => {
        const item = event.target.closest('.icon-picker-item');
        if (item) chooseIcon(item.dataset.icon);
    });
});
