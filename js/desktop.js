// js/desktop.js - Wide screens (1024px and up), with assets/css/desktop.css. Phones are left alone.
//   * the sidebar stays in reach beside an open page: another item switches to its page, Dashboard goes back to the rooms,
//     and the one you're on is marked
//   * a click beside a window closes it, as its ✕ would
//   * the dashboard's rooms pack upward instead of leaving gaps under the short ones

const DESKTOP = window.matchMedia('(min-width: 1024px)');

// The pages, by their popup's id: the sidebar item (js/ui.js SETTINGS_ITEMS) each belongs to
const DESKTOP_PAGES = {
    'all-devices-popup': 'showDefaultRoomDevices()',
    'room-popup': 'showRoomManagement()',
    'group-popup': 'showGroupManagement()',
    'scenes-popup': 'showScenes()',
    'remote-popup': 'showRemoteManagement()',
    'cameras-popup': 'showCameras()',
    'footage-popup': 'showCameras()',
    'schedule-manager': 'showScheduleManager()',
    'electricity-popup': 'showElectricitySettings()',
    'house-map-popup': 'showHouseMap()',
    'weather-popup': 'showWeather()',
    'all-temps-popup': 'showSensors()',
    'activity-popup': 'showActivity()',
    'server-popup': 'showServerPage()',
    'network-popup': 'showNetwork()',
    'notifications-popup': 'showNotifications()',
    'user-popup': 'showUserManagement()',
    'account-popup': 'showAccount()'
};

// The sidebar's Dashboard: its click has closed the open page already (below)
function showDashboard() {
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

(function () {
    const isPage = popup => popup.id in DESKTOP_PAGES && !popup.matches('.one-room, .activity-target-popup');

    // ---- The sidebar: mark the page on top
    function markCurrent() {
        const page = window.homeioPopups.open().filter(isPage).pop();
        const action = page ? DESKTOP_PAGES[page.id] : 'showDashboard()';
        document.querySelectorAll('.desktop-sidebar-item').forEach(item => {
            const current = item.dataset.onclick === action;
            item.classList.toggle('current', current);
            if (current) item.setAttribute('aria-current', 'page'); else item.removeAttribute('aria-current');
        });
    }

    // Under an open popup the dashboard doesn't scroll; the width of its scrollbar stays reserved
    function popupsChanged() {
        const root = document.documentElement;
        const any = window.homeioPopups.open().length > 0;
        if (any && !root.classList.contains('popup-open')) {
            root.style.setProperty('--scrollbar', `${window.innerWidth - root.clientWidth}px`);
        }
        root.classList.toggle('popup-open', any);
        markCurrent();
    }
    document.addEventListener('homeio-popups', popupsChanged);

    // Before a sidebar item opens its page: close what's open, top first. One that stays open (it asked about a change
    // that couldn't be saved) keeps its place, and nothing else opens.
    document.addEventListener('click', event => {
        const item = event.target.closest?.('.desktop-sidebar-item');
        if (!item || !DESKTOP.matches) return;
        const action = item.dataset.onclick;
        if (action !== 'showDashboard()' && !Object.values(DESKTOP_PAGES).includes(action)) return;  // Demo, Logout, the labels
        const open = window.homeioPopups.open();
        const stay = open.length === 1 && isPage(open[0]) && DESKTOP_PAGES[open[0].id] === action;  // already there
        if (stay || !open.reverse().every(popup => window.homeioPopups.close(popup))) {
            event.preventDefault();
            event.stopPropagation();
        }
    }, true);

    // ---- Windows: a click on the dimmed page closes the one on top. Only when the press began there too, so selecting
    // text and letting go outside doesn't.
    let pressed = null;
    document.addEventListener('pointerdown', event => { pressed = event.target; }, true);
    document.addEventListener('click', event => {  // some windows close themselves this way: not for such a drag either
        if (DESKTOP.matches && event.target !== pressed && event.target.matches?.('.popup-overlay')) event.stopPropagation();
    }, true);
    document.addEventListener('click', event => {
        const popup = event.target;
        if (!DESKTOP.matches || popup !== pressed || !popup.matches?.('.popup-overlay') || isPage(popup)) return;
        if (window.homeioPopups.isOpen(popup)) window.homeioPopups.close(popup);  // unless its own code just did
    });

    // ---- The dashboard: each room goes under the shortest column, in order. A room keeps its column while it's open (cards
    // change height all day: rooms shouldn't trade places) unless moving them would save a good deal of height.
    const GAP = 20;          // as desktop.css: the grid's gap and its narrowest column
    const ROOM_WIDTH = 350;
    const WORTH_MOVING = 300;
    let columns = new Map();  // room → its column
    let packedFor = '';       // the rooms and the number of columns that was worked out for

    function arrange(rooms, count) {
        const heights = Array(count).fill(0);
        const placed = new Map();
        rooms.forEach(([key, height]) => {
            const column = heights.indexOf(Math.min(...heights));
            placed.set(key, column);
            heights[column] += height;
        });
        return { placed, tallest: Math.max(...heights) };
    }

    function packRooms() {
        const box = document.getElementById('tab-contents');
        if (!box) return;
        const panels = [...box.children];
        if (!DESKTOP.matches) {
            box.classList.remove('packed');
            panels.forEach(panel => { panel.style.gridColumn = panel.style.gridRowEnd = ''; });
            return;
        }
        const count = Math.max(1, Math.floor((box.clientWidth + GAP) / (ROOM_WIDTH + GAP)));  // as the grid's auto-fill does
        const shown = panels.filter(panel => panel.offsetHeight > 0);
        const rooms = shown.map(panel => [panel.dataset.room, Math.ceil(panel.getBoundingClientRect().height) + GAP]);
        const now = `${count}:${rooms.map(([key]) => key)}`;
        const best = arrange(rooms, count);
        const heights = Array(count).fill(0);
        rooms.forEach(([key, height]) => { heights[columns.get(key) ?? 0] += height; });
        if (now !== packedFor || Math.max(...heights) - best.tallest > WORTH_MOVING) {
            columns = best.placed;
            packedFor = now;
        }
        box.classList.add('packed');
        shown.forEach((panel, i) => {
            panel.style.gridColumn = String(columns.get(rooms[i][0]) + 1);
            panel.style.gridRowEnd = `span ${rooms[i][1]}`;
        });
    }

    function start() {
        const box = document.getElementById('tab-contents');
        if (!box) return;
        const sizes = new ResizeObserver(packRooms);
        const watch = () => {
            sizes.disconnect();
            sizes.observe(box);
            [...box.children].forEach(panel => sizes.observe(panel));
            packRooms();
            markCurrent();  // the sidebar is redrawn with the rooms
        };
        new MutationObserver(watch).observe(box, { childList: true });
        DESKTOP.addEventListener('change', packRooms);
        watch();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
