// js/desktop.js - Wide screens (1024px and up), with assets/css/desktop.css. Phones are left alone.
//   * the sidebar stays in reach beside an open page: another item switches to its page, Dashboard goes back to the rooms,
//     and the one you're on is marked
//   * a click beside a window closes it, as its ✕ would
//   * the dashboard's rooms, and the cards on the Devices page, pack upward instead of leaving gaps under the short ones
//   * Rooms, Groups, Remotes and Users: one card is picked, and its settings show beside the list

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

    // ---- The dashboard: rooms in columns, arranged to fit the window without scrolling when they can. Each goes under the
    // shortest column, in order; if that's too tall, other arrangements are tried, then one more column (narrower ones).
    // Rooms then stay where they are (cards change height all day) unless moving them makes it fit or saves a lot of height.
    const GAP = 12;          // as desktop.css: the grid's gap
    const ROOM_WIDTH = 350;  // a comfortable column, and the narrowest one worth having to fit everything
    const TIGHT_WIDTH = 380; // below this a status line wraps, so the cards use smaller text
    const ROOM_MIN_WIDTH = 290;
    const WORTH_MOVING = 300;
    const MAX_TRIES = 20000;
    let columns = new Map();  // room → its column
    let packed = { rooms: '', width: 0, height: 0, count: 0 };  // what that was worked out for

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

    // As arrange(), but when that's taller than the room there is, look for one that fits (or the shortest found)
    function arrangeToFit(rooms, count, available) {
        let best = arrange(rooms, count);
        const heights = Array(count).fill(0);
        const at = [];
        let tries = 0;
        const place = i => {
            if (best.tallest <= available || ++tries > MAX_TRIES) return;
            if (i === rooms.length) {
                best = { placed: new Map(rooms.map(([key], n) => [key, at[n]])), tallest: Math.max(...heights) };
                return;
            }
            const order = heights.map((_, column) => column).sort((a, b) => heights[a] - heights[b] || a - b);
            let triedEmpty = false;  // empty columns are all alike
            for (const column of order) {
                if (!heights[column]) {
                    if (triedEmpty) continue;
                    triedEmpty = true;
                }
                if (heights[column] + rooms[i][1] >= best.tallest) continue;
                heights[column] += rooms[i][1];
                at[i] = column;
                place(i + 1);
                heights[column] -= rooms[i][1];
            }
        };
        place(0);
        return best;
    }

    function packRooms() {
        const box = document.getElementById('tab-contents');
        if (!box) return;
        const panels = [...box.children];
        if (!DESKTOP.matches) {
            box.classList.remove('packed', 'tight');
            box.style.gridTemplateColumns = '';
            panels.forEach(panel => { panel.style.gridColumn = panel.style.gridRowEnd = ''; });
            packed.count = 0;
            return;
        }
        const shown = panels.filter(panel => panel.offsetHeight > 0);
        if (!shown.length) return;
        const setCount = count => {
            box.style.gridTemplateColumns = `repeat(${count}, minmax(0, 1fr))`;
            box.classList.toggle('tight', (box.clientWidth + GAP) / count - GAP < TIGHT_WIDTH);  // desktop.css: smaller cards
        };
        const measure = () => shown.map(panel => [panel.dataset.room, Math.ceil(panel.getBoundingClientRect().height) + GAP]);
        const width = box.clientWidth;
        const available = window.innerHeight - (box.getBoundingClientRect().top + window.scrollY);
        const names = String(shown.map(panel => panel.dataset.room));
        box.classList.add('packed');

        let rooms = null;
        // (the page's scrollbar coming or going, about 15px, isn't a new width)
        let again = !packed.count || names !== packed.rooms || Math.abs(width - packed.width) > 20 || Math.abs(available - packed.height) > 20;
        if (!again) {
            setCount(packed.count);
            rooms = measure();
            const heights = Array(packed.count).fill(0);
            rooms.forEach(([key, height]) => { heights[columns.get(key)] += height; });
            const tallest = Math.max(...heights);
            if (tallest > available) {
                const best = arrangeToFit(rooms, packed.count, available - GAP);
                again = best.tallest <= available - GAP || tallest - best.tallest > WORTH_MOVING;
            }
        }
        if (again) {
            const fitting = each => Math.max(1, Math.floor((width + GAP) / (each + GAP)));
            const most = Math.min(shown.length, fitting(ROOM_MIN_WIDTH));
            let chosen = null;
            for (let count = Math.min(most, fitting(ROOM_WIDTH)); count <= most; count++) {
                setCount(count);  // narrower columns change the cards' heights
                const sizes = measure();
                const best = arrangeToFit(sizes, count, available - GAP);
                if (!chosen || best.tallest < chosen.tallest) chosen = { ...best, count };
                if (best.tallest <= available - GAP) break;
            }
            setCount(chosen.count);
            columns = chosen.placed;
            packed = { rooms: names, width, height: available, count: chosen.count };
            rooms = measure();
        }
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
        window.addEventListener('resize', packRooms);  // its height
        watch();
    }

    // ---- Devices: the air conditioners' cards are taller than the rest. The list is redrawn whole, in place.
    const DEVICE_GAP = 8;  // as styles.css and desktop.css: #all-devices-list
    const DEVICE_WIDTH = 400;
    function packDevices(box) {
        const cards = [...box.children];
        const pack = DESKTOP.matches && cards.length > 1;
        box.classList.toggle('packed', pack);
        if (!pack) {
            cards.forEach(card => { card.style.gridColumn = card.style.gridRowEnd = ''; });
            return;
        }
        if (!box.clientWidth) return;
        const count = Math.max(1, Math.floor((box.clientWidth + DEVICE_GAP) / (DEVICE_WIDTH + DEVICE_GAP)));
        const sizes = cards.map((card, i) => [i, Math.ceil(card.getBoundingClientRect().height) + DEVICE_GAP]);
        const { placed } = arrange(sizes, count);
        cards.forEach((card, i) => {
            card.style.gridColumn = String(placed.get(i) + 1);
            card.style.gridRowEnd = `span ${sizes[i][1]}`;
        });
    }
    document.addEventListener('homeio-popups', () => {
        const box = document.getElementById('all-devices-list');
        if (!box || box.dataset.packing) return;
        box.dataset.packing = '1';
        new MutationObserver(() => packDevices(box)).observe(box, { childList: true });
        new ResizeObserver(() => packDevices(box)).observe(box.parentElement);
        packDevices(box);
    });

    // ---- Rooms, Groups, Remotes, Users: which card's settings show. A new card's form goes first; then one the page opened
    // itself (.expanded: a room just added, a remote just changed) or the one clicked; else the one from before, or the first.
    const cardKey = card => card.dataset.roomId ?? card.dataset.groupsGroupId ?? card.dataset.userId ?? card.dataset.remote;
    function splitList(list) {
        let picked = null, expanded = null, scrolled = 0;
        const pick = () => {
            const cards = [...list.children].filter(card => card.classList.contains('room-card'));
            const keyed = cards.filter(card => cardKey(card) !== undefined);
            const open = keyed.find(card => card.classList.contains('expanded'));
            const openKey = open ? cardKey(open) : null;
            if (openKey !== null && openKey !== expanded && openKey !== picked) {
                picked = openKey;
                scrolled = 0;
            }
            expanded = openKey;
            const form = cards.find(card => card.id.startsWith('new-') && card.style.display !== 'none');
            const current = form || keyed.find(card => cardKey(card) === picked) || keyed[0];
            if (!current) return;
            if (!form) picked = cardKey(current);
            const redrawn = !current.classList.contains('picked');
            cards.forEach(card => card.classList.toggle('picked', card === current));
            if (redrawn && !form) current.querySelector('.room-card-content').scrollTop = scrolled;
        };
        list.addEventListener('click', event => {
            const header = event.target.closest('.room-card-header');
            const key = header && !event.target.closest('button') ? cardKey(header.parentElement) : undefined;
            if (key === undefined || key === picked) return;
            picked = key;
            scrolled = 0;
            list.parentElement.scrollTop = 0;  // Users: the panel scrolls
            pick();
        }, true);
        list.addEventListener('scroll', event => {
            if (event.target.matches?.('.picked > .room-card-content')) scrolled = event.target.scrollTop;
        }, true);
        new MutationObserver(pick).observe(list, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'style'] });
        pick();
    }

    function startAll() {
        start();
        ['room-list', 'group-list', 'remote-list', 'user-list'].map(id => document.getElementById(id)).filter(Boolean).forEach(splitList);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', startAll); else startAll();
})();
