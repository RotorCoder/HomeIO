// js/custom-icons.js - Icons HomeIO draws itself, for things the free Font Awesome set has no icon for. Each has a
// Font Awesome-style name (Font Awesome Pro's name where it has one) so it's stored and chosen like any other icon:
// the icon picker lists them first (its HomeIO category), and device cards draw them, lit while the device is on and
// in the card's icon color while it's off (styles.css .custom-icon).

// The check in a washer's or dryer's corner while its load is done (styles.css shows it in the appliance-done state)
const LAUNDRY_DONE_BADGE = `<g class="laundry-done-badge"><circle cx="26" cy="26" r="5.2" />
    <path d="M23.6 26.1 L25.4 27.9 L28.6 24.4" /></g>`;

const CUSTOM_ICONS = {
    // A torchiere floor lamp: a bowl shade on a thin pole, its light thrown up from the bowl while it's on
    'fa-lamp-floor': {
        label: 'floor lamp',
        fallback: 'fa-lightbulb',  // where only a Font Awesome icon fits
        terms: 'floor lamp torchiere uplight standing light',
        svg: () => `
            <svg class="custom-icon lamp-floor" viewBox="0 0 24 40" role="img" aria-label="Floor lamp">
                <path class="lamp-glow" d="M3.5 4.5 L0 0 H24 L20.5 4.5 Z" />
                <path class="lamp-bowl" d="M3.5 4.5 H20.5 Q20 10 15.5 12 H8.5 Q4 10 3.5 4.5 Z" />
                <path class="lamp-stand" d="M10.3 12 L12 15 L13.7 12 M12 15 V35.5" />
                <ellipse class="lamp-base" cx="12" cy="36.6" rx="5.2" ry="1.7" />
            </svg>`
    },
    // A small table lamp: a tapered shade on a short neck and a round base, the shade lit and glowing while it's on
    'fa-lamp': {
        label: 'table lamp',
        fallback: 'fa-lightbulb',
        terms: 'table lamp desk nightstand bedside light',
        svg: () => `
            <svg class="custom-icon table-lamps" viewBox="0 0 24 30" role="img" aria-label="Table lamp">
                ${tableLampSvg(12, 3)}
            </svg>`
    },
    // Two of them on nightstands either side of a bed (the headboard and a pillow between them)
    'fa-lamps-bedside': {
        label: 'bedside lamps',
        fallback: 'fa-bed',
        terms: 'bedside lamps nightstand table bed bedroom pair two lights',
        svg: () => `
            <svg class="custom-icon table-lamps bedside" viewBox="0 0 48 32" role="img" aria-label="Lamps either side of the bed">
                <path class="lamp-furniture" d="M2 20 H14 V30 H2 Z M2 25 H14 M34 20 H46 V30 H34 Z M34 25 H46" />
                <path class="lamp-furniture bed" d="M17 30 V13 Q24 10 31 13 V30 M17 24 H31" />
                <ellipse class="lamp-furniture bed" cx="24" cy="19.5" rx="4" ry="1.8" />
                ${tableLampSvg(8, 2.5, .85)}${tableLampSvg(40, 2.5, .85)}
            </svg>`
    },
    // A shelf floor lamp: a tall, narrow frame with a glowing box shade at the top and open shelves below it
    'fa-lamp-shelf': {
        label: 'shelf lamp',
        fallback: 'fa-lightbulb',
        terms: 'shelf floor lamp etagere tower column standing light',
        svg: () => `
            <svg class="custom-icon shelf-lamps" viewBox="0 0 16 34" role="img" aria-label="Shelf lamp">
                ${shelfLampSvg(2, 4, 7.6, 29, 4.4)}
            </svg>`
    },
    // Two of them either side of a TV on a low, long TV stand
    'fa-lamps-tv': {
        label: 'TV lamps',
        fallback: 'fa-tv',
        terms: 'tv television lamps shelf floor living room pair two lights stand',
        svg: () => `
            <svg class="custom-icon shelf-lamps tv" viewBox="0 0 48 32" role="img" aria-label="Lamps either side of the TV">
                <path class="lamp-furniture" d="M13.5 9 H34.5 V22 H13.5 Z M22 22 V25 H26 V22 M10.5 25 H37.5 V29.5 H10.5 Z M12 29.5 V31 M36 29.5 V31" />
                ${shelfLampSvg(2, 1, 7, 30)}${shelfLampSvg(39, 1, 7, 30)}
            </svg>`
    },
    // A classic top-load washer, seen from a little above: the cabinet, the lid on top, and the control panel standing
    // up along the back with its dials.
    // Running (the card's appliance-running state) it wobbles like an agitator mid-cycle; Done shows a check.
    'fa-washer-top': {
        label: 'top-load washer',
        fallback: 'fa-shirt',
        terms: 'washer washing machine laundry top load agitator',
        svg: () => `
            <svg class="custom-icon laundry-machine washer-top" viewBox="0 0 34 32" role="img" aria-label="Washer">
                <path class="wash-motion" d="M1.2 16 Q-0.2 20 1.2 24 M32.8 14 Q34.2 18 32.8 22" />
                <g class="machine-body">
                    <path class="machine-line" d="M3 13 H25 V30 H3 Z M25 13 L30 9 V26 L25 30 M3 13 L8 9 H30 M8 9 V4 H30 V9" />
                    <path class="machine-line thin" d="M8.5 12 L11.5 10 H25.5 L22.5 12 Z" />
                    <circle class="machine-fill" cx="13" cy="6.5" r="1.1" /><circle class="machine-fill" cx="25" cy="6.5" r="1.1" />
                    <path class="machine-line thin" d="M17 6.5 H21" />
                </g>
                ${LAUNDRY_DONE_BADGE}
            </svg>`
    },
    // A front-load dryer, drawn like the washer (same angle, controls on a panel at the back of the top): the cabinet and its square, round-cornered door. Running, clothes tumble behind the
    // warm-lit window; with its door open (being loaded or unloaded) the door swings out; Done shows a check.
    'fa-dryer-front': {
        label: 'front-load dryer',
        fallback: 'fa-wind',
        terms: 'dryer clothes dryer laundry front load tumble',
        svg: () => `
            <svg class="custom-icon laundry-machine dryer-front" viewBox="0 0 34 32" role="img" aria-label="Dryer">
                <g class="machine-body">
                    <path class="machine-line" d="M3 13 H25 V30 H3 Z M25 13 L30 9 V26 L25 30 M3 13 L8 9 H30 M8 9 V4 H30 V9" />
                    <circle class="machine-fill" cx="13" cy="6.5" r="1.1" /><circle class="machine-fill" cx="25" cy="6.5" r="1.1" />
                    <path class="machine-line thin" d="M17 6.5 H21" />
                    <rect class="dry-glow" x="10" y="17.3" width="8" height="8.4" rx="1.3" />
                    <g class="dry-tumble">
                        <rect x="11.4" y="18.9" width="2.9" height="2" rx=".8" fill="#60a5fa" />
                        <rect x="14.4" y="22.3" width="2.7" height="2" rx=".8" fill="#f472b6" />
                        <circle cx="15.4" cy="19.6" r="1.1" fill="#facc15" />
                        <circle cx="12.3" cy="23.4" r=".9" fill="#4ade80" />
                    </g>
                    <g class="dry-door">
                        <rect class="machine-line" x="7.8" y="15.3" width="12.4" height="12.4" rx="2.2" />
                        <rect class="machine-line thin" x="10" y="17.5" width="8" height="8" rx="1.3" />
                    </g>
                </g>
                ${LAUNDRY_DONE_BADGE}
            </svg>`
    },
    // A Vornado-style air circulator in a three-quarter view, facing front left: the round face (drawn squashed, as
    // seen at an angle) with its swirl grille and centre badge, the deep shell behind it, held at its pivots by the
    // stand's two arms (one each side, the far one with the knob), on a low base. On, the blades spin behind the grille and breeze drifts out of the front.
    'fa-fan-circulator': {
        label: 'air circulator fan',
        fallback: 'fa-fan',
        terms: 'fan circulator vornado desk table air breeze',
        svg: () => {
            // the grille's swirl: curved vanes from the badge out to the ring (in the face's own, unsquashed drawing)
            const vanes = Array.from({ length: 12 }, (_, i) => {
                const a = i * Math.PI / 6;
                const p = (r, t) => `${(15 + r * Math.cos(t)).toFixed(2)} ${(13 + r * Math.sin(t)).toFixed(2)}`;
                return `M${p(2.6, a)} Q${p(6.8, a + .55)} ${p(9.4, a + 1.25)}`;
            }).join(' ');
            return `
            <svg class="custom-icon circulator-fan angled" viewBox="0 0 32 32" role="img" aria-label="Fan">
                <path class="fan-breeze" d="M1.8 5.5 Q0 7.5 1.8 9.5 M.6 10 Q-1.2 12 .6 14" />
                <path class="fan-line" d="M2.6 27.6 H25.6 L27.4 29.6 Q27.8 30.5 26.8 30.5 H2.2 Q1 30.5 1.3 29.2 Q1.7 27.6 2.6 27.6 Z" />
                <path class="fan-line" d="M3.1 15.4 L2 27.6 M5.2 19 L5.6 27.6" />
                <circle class="fan-fill" cx="3.9" cy="14.8" r="1.2" />
                <path class="fan-line" d="M20.6 15.2 L22.4 27.6 M23.4 14.6 L26 27.6" />
                <path class="fan-line" d="M12 2.6 Q19.4 1.7 22.4 7.2 Q24.8 13 22.2 19.4 Q19.6 24.6 12 23.4" />
                <path class="fan-line thin" d="M15.4 3.1 Q21.2 4.8 21.6 13 Q21.2 21.4 15.6 22.9" />
                <circle class="fan-fill" cx="22.2" cy="14.6" r="1.3" />
                <circle class="fan-fill" cx="24" cy="22.6" r="1" />
                <g transform="scale(.8 1)">
                    <g class="fan-blades">
                        ${[0, 90, 180, 270].map(a => `<path transform="rotate(${a} 15 13)" d="M15 13 Q15.5 6.5 19.5 5.8 Q18.6 10.2 15 13 Z" />`).join('')}
                    </g>
                    <circle class="fan-line" cx="15" cy="13" r="10.4" />
                    <path class="fan-line thin" d="${vanes}" />
                    <circle class="fan-hub" cx="15" cy="13" r="2.6" />
                </g>
            </svg>`;
        }
    },
    // A sump pump: the pump standing in water, its float switch bobbing on the surface, and the discharge pipe (with
    // its check valve) going straight up. Pumping (styles.css .appliance-pumping), water rushes up the pipe and the
    // water level drops.
    'fa-sump-pump': {
        label: 'sump pump',
        fallback: 'fa-water',
        terms: 'sump pump basement pit water drain flood',
        svg: () => `
            <svg class="custom-icon sump-pump" viewBox="0 0 32 32" role="img" aria-label="Sump pump">
                <rect class="sp-water" x="2.5" y="18" width="27" height="11.2" rx="1.5" />
                <path class="sp-wave" d="M2.5 18 q1.7 -1 3.4 0 t3.4 0 t3.4 0 t3.4 0 t3.4 0 t3.4 0 t3.4 0 t3.4 0" />
                <path class="sp-line" d="M1.5 29.5 H30.5" />
                <path class="sp-pipe" d="M16 20.5 V1.5" />
                <path class="sp-flow" d="M16 20.5 V1.5" />
                <rect class="sp-fill" x="14.4" y="8.5" width="3.2" height="3.2" rx=".6" />
                <path class="sp-line thin" d="M19.4 23 L22 18.6" />
                <circle class="sp-fill sp-float" cx="22.3" cy="17.9" r="1.2" />
                <rect class="sp-fill" x="12.6" y="20.5" width="6.8" height="8" rx="1.7" />
                <path class="sp-line thin sp-grate" d="M13.5 26.8 H18.5" />
            </svg>`
    },
    // A Pelonis-style dehumidifier, turned like the washer and dryer: a tall cabinet rounded over the top front, a honeycomb
    // grille down its side, the water tank across the bottom with a level window. Its fan running, air rises from the
    // top; drying (the compressor on), water drips into the tank too (styles.css .appliance-fan / .appliance-drying).
    'fa-dehumidifier': {
        label: 'dehumidifier',
        fallback: 'fa-droplet-slash',
        terms: 'dehumidifier humidity damp basement water tank dry',
        svg: () => `
            <svg class="custom-icon dehumidifier" viewBox="0 0 30 34" role="img" aria-label="Dehumidifier">
                <g transform="translate(30 0) scale(-1 1)">  <!-- drawn facing right; turned like the washer and dryer -->
                <path class="dh-air" d="M12 4 Q10.5 2.5 12 1 M17 4 Q15.5 2.5 17 1 M22 4 Q20.5 2.5 22 1" />
                <path class="dh-water" d="M10.2 28.6 V25.8 Q14.5 25 18 25.8 T25.8 25.8 V28.6 Z" />
                <g class="dh-drops">
                    <path d="M14 20.8 q-.9 1.2 0 1.7 q.9 -.5 0 -1.7 Z" />
                    <path d="M19.5 21.6 q-.9 1.2 0 1.7 q.9 -.5 0 -1.7 Z" />
                </g>
                <path class="dh-line" d="M9.5 7.5 H23 Q26.5 7.5 26.5 11 V29.5 H9.5 Z M9.5 7.5 L4 5.5 H18.5 Q22.5 5.5 23 7.5 M4 5.5 V27.5 L9.5 29.5" />
                <path class="dh-line thin" d="M9.5 20 H26.5 M4 18.5 L9.5 20 M12.5 6.5 H17.5" />
                <path class="dh-line thin" d="M22.8 22 V27.5" />
                <g class="dh-grille">
                    ${[0, 1, 2, 3, 4].map(row => [0, 1].map(col =>
                        `<circle cx="${5.6 + col * 2.1 + (row % 2) * 1}" cy="${8.6 + row * 1.9 + col * .4}" r=".55" />`).join('')).join('')}
                </g>
                </g>
            </svg>`
    },
    // A car battery on its trickle charger: the case with its lid and posts, the red and black clamps on them and their
    // cables going up to the charger. On, it's full and in color; drawing power, it fills up over and over with a bolt on
    // the front (styles.css .icon-charging, js/devices.js chargingIcon).
    'fa-car-battery-charger': {
        label: 'car battery charger',
        fallback: 'fa-car-battery',
        terms: 'car battery charger trickle maintainer tender jumper clamps automotive 12v',
        svg: () => `
            <svg class="custom-icon battery-charger" viewBox="0 0 34 34" role="img" aria-label="Car battery charger">
                <path class="bc-case" d="M2 17 L8 12.4 H31.6 V27 L25.6 32.2 H3.2 Q2 32.2 2 31 Z" />
                <rect class="bc-level" x="3.2" y="20.9" width="21.4" height="10.3" />
                <path class="bc-line" d="M2 17 H25.6 V32.2 H3.2 Q2 32.2 2 31 Z M2 17 L8 12.4 H31.6 L25.6 17 M31.6 12.4 V27 L25.6 32.2 M2 20.3 H25.6 L31.6 15.7" />
                <path class="bc-cable bc-red" d="M9.6 8 C9.6 3 15.6 5.4 15.6 .8" />
                <path class="bc-cable bc-black" d="M24.4 8 C24.4 3 18.4 5.4 18.4 .8" />
                <path class="bc-clamp bc-red" d="M7.9 7.6 H11.3 L12.3 14.6 H6.9 Z" />
                <path class="bc-clamp bc-black" d="M22.7 7.6 H26.1 L27.1 14.6 H21.7 Z" />
                <path class="bc-mark" d="M4.8 26 H9.2 M7 23.8 V28.2 M18.4 26 H22.8" />
                <path class="bc-bolt" d="M15 21 L10.4 26.6 H13.4 L12.4 30.8 L17.2 24.8 H14.2 Z" />
            </svg>`
    },
    // The shop's compact refrigerator (a black Danby): its bowed door with the grip along the top, the oval badge, the top
    // hinge and the blue sticker, turned like the washer and dryer. Its compressor running, a snowflake turns on the door; its
    // heating pad on, warmth rises there instead (styles.css .appliance-cooling / -heating, js/devices.js applianceIconClass).
    'fa-refrigerator-compact': {
        label: 'compact refrigerator',
        fallback: 'fa-temperature-low',
        terms: 'refrigerator fridge mini compact bar beer drinks cooler freezer shop garage',
        svg: () => `
            <svg class="custom-icon compact-fridge" viewBox="0 0 30 34" role="img" aria-label="Refrigerator">
                <path class="fr-line fr-side" d="M21 8.8 L26.6 3.6 V25.2 L21 30.6 Z" />
                <path class="fr-line fr-top" d="M3 8.8 L8.6 3.6 H26.6 L21 8.8 Q12 10.8 3 8.8 Z" />
                <path class="fr-line fr-door" d="M3 8.8 Q12 10.8 21 8.8 V30.6 Q12 32.6 3 30.6 Z" />
                <path class="fr-line thin" d="M3.6 13.5 Q12 15.5 20.4 13.5 M5.7 17.4 V28" />
                <path class="fr-line fr-hinge" d="M19.4 6.2 L21.2 6.6" />
                <ellipse class="fr-badge" cx="12" cy="12.2" rx="2.7" ry="1" />
                <rect class="fr-sticker" x="16.9" y="16.2" width="2.2" height="2.2" rx=".3" />
                <path class="fr-heat" d="M8.4 27 q-1.7 -1.9 0 -3.8 t0 -3.8 M12 27 q-1.7 -1.9 0 -3.8 t0 -3.8 M15.6 27 q-1.7 -1.9 0 -3.8 t0 -3.8" />
                <g class="fr-snow">
                    ${[0, 60, 120, 180, 240, 300].map(a => `<path transform="rotate(${a} 12 23.2)" d="M12 23.2 V18.6 M10.6 19.4 L12 20.8 L13.4 19.4" />`).join('')}
                </g>
            </svg>`
    },
    // The kitchen's side-by-side refrigerator (a stainless Whirlpool) at the angle of the washer and dryer: the freezer
    // door on the left with its ice and water dispenser, the wider refrigerator door, and their long handles. On the
    // Refrigerator card (js/fridge.js) each half lights its own door by its state (styles.css .side-fridge).
    'fa-refrigerator': {
        label: 'refrigerator',
        fallback: 'fa-temperature-low',
        terms: 'refrigerator fridge freezer side by side kitchen stainless ice water dispenser whirlpool',
        svg: () => `
            <svg class="custom-icon side-fridge" viewBox="0 0 30 34" role="img" aria-label="Side-by-side refrigerator">
                <path class="sf-line sf-side" d="M21.6 7.4 L26.8 2.8 V26.4 L21.6 31 Z" />
                <path class="sf-line sf-top" d="M3 7.4 L8.2 2.8 H26.8 L21.6 7.4 Z" />
                <path class="sf-line sf-door sf-freezer" d="M3 7.4 H10.8 V31 H3 Z" />
                <path class="sf-line sf-door sf-fridge" d="M10.8 7.4 H21.6 V31 H10.8 Z" />
                <path class="sf-line sf-handle" d="M9 12 V24 M12.6 12 V24" />
                <rect class="sf-dispenser" x="4.4" y="15" width="3" height="5.6" rx=".4" />
                <path class="sf-line sf-foot" d="M4.6 32.4 H6.6 M18 32.4 H20" />
            </svg>`
    },
    // A SONOFF MINI-ZBD dry-contact relay at the angle of the washer and dryer: a white box with three screw terminals along the top,
    // six along the bottom and its round button. On its front, the contact: open when off; on, the arm swings closed and
    // the light by the button comes on (styles.css .sonoff-relay).
    'fa-relay': {
        label: 'relay',
        fallback: 'fa-toggle-on',
        terms: 'relay sonoff mini zigbee dry contact switch module',
        svg: () => `
            <svg class="custom-icon sonoff-relay" viewBox="0 0 32 32" role="img" aria-label="Relay">
                <path class="rl-side" d="M2.8 9.6 L8 4.2 Q8.9 3.2 10.3 3.2 H27.3 Q29.8 3.2 29.8 5.7 V22.4 Q29.8 23.7 28.9 24.6 L22.6 30" />
                <path class="rl-edge" d="M22.6 9.6 L29 3.9" />
                <rect class="rl-front" x="2" y="9" width="21.5" height="21.5" rx="2.6" />
                ${[5.7, 9, 12.3].map(x => `<circle class="rl-screw" cx="${x}" cy="13" r="1.15" />`).join('')}
                ${[4.9, 8.04, 11.18, 14.32, 17.46, 20.6].map(x => `<circle class="rl-screw" cx="${x}" cy="27" r="1.05" />`).join('')}
                <circle class="rl-button" cx="19.1" cy="13.6" r="1.9" />
                <path class="rl-wire" d="M5 21 H7.6 M17.9 21 H20.5" />
                <path class="rl-arm" d="M7.6 21 H17.9" />
                <circle class="rl-post" cx="7.6" cy="21" r="1.25" />
                <circle class="rl-post" cx="17.9" cy="21" r="1.25" />
            </svg>`
    },
    // A plant shelf: a wooden frame with three shelves of potted plants, a grow light bar above each shelf. On, the
    // bars glow and light the plants below; off, it's all in the icon color.
    'fa-plant-shelf': {
        label: 'plant shelf lights',
        fallback: 'fa-seedling',
        terms: 'plant shelf grow lights plants shelves rack garden',
        svg: () => `
            <svg class="custom-icon plant-shelf" viewBox="0 0 32 32" role="img" aria-label="Plant shelf">
                ${[[6.6, 13.6], [14.8, 21.8], [23, 30]].map(([bar, shelf]) =>
                    `<path class="shelf-glow" d="M6 ${bar + 1.2} H20 L22.5 ${shelf} H3.5 Z" />`).join('')}
                <path class="shelf-frame" d="M3 5.4 V30.6 M23 5.4 V30.6 M28.8 1.6 V26.6 M3 5.4 L8.8 1.6 H28.8 M3 5.4 H23 L28.8 1.6
                    ${[13.6, 21.8, 30].map(y => `M3 ${y} H23 L28.8 ${+(y - 3.8).toFixed(1)}`).join(' ')}" />
                ${[6.6, 14.8, 23].map(y => `<rect class="shelf-bar" x="6" y="${y}" width="14" height="1.2" rx=".6" />`).join('')}
                ${[[8, 13.6], [17.6, 13.6], [13, 21.8], [7.6, 30], [18.4, 30]].map(([x, y]) => plantSvg(x, y)).join('')}
            </svg>`
    },
    // The house (a low ranch with a porch gable and chimney) with a string of coloured bulbs along its roofline,
    // twinkling while they're on
    'fa-lights-holiday': {
        label: 'roof lights',
        fallback: 'fa-house',
        terms: 'christmas holiday lights string roof house outdoor',
        svg: () => `
            <svg class="custom-icon roof-lights" viewBox="0 0 44 30" role="img" aria-label="Lights along the roof">
                <path class="roof-house" d="M4 17 V27 H40 V17 M15.5 17 V27 M28.5 17 V27 M21 27 V22.5 H23 V27 M7 20 V24 M10 20 V24 M33 20 H37 V23 H33 Z" />
                <path class="roof-chimney" d="M16 11.5 V5.5 H19 V9.5" />
                <path class="roof-line" d="M2 17 L9 12 H35 L42 17 Z M14 17 L22 8 L30 17" />
                ${Array.from({ length: 11 }, (_, i) => `<ellipse class="roof-bulb" cx="${4 + i * 3.6}" cy="19" rx="1.6" ry="2.1" />`).join('')}
            </svg>`
    }
};

// One table lamp centred on x with its shade's top at y (scale shrinks it): its light, shade, neck and base
function tableLampSvg(x, y, scale = 1) {
    const k = n => +(n * scale).toFixed(2);
    const top = y, bottom = y + k(9), neck = bottom + k(6);
    return `
        <path class="lamp-glow" d="M${x - k(9)} ${bottom} L${x - k(11)} ${bottom + k(7)} H${x + k(11)} L${x + k(9)} ${bottom} Z" />
        <path class="lamp-shade" d="M${x - k(5)} ${top} H${x + k(5)} L${x + k(9)} ${bottom} H${x - k(9)} Z" />
        <path class="lamp-stand" d="M${x} ${bottom} V${neck}" />
        <path class="lamp-base" d="M${x - k(4.5)} ${neck + k(2.5)} H${x + k(4.5)} Q${x + k(4)} ${neck} ${x} ${neck} Q${x - k(4)} ${neck} ${x - k(4.5)} ${neck + k(2.5)} Z" />`;
}

// One shelf lamp, its front w wide and h tall with its top left at x, y: a glow around the box shade, the shade (the top
// third), and the frame with its shelves. With a depth it's turned like the washer and dryer, its top and right side
// showing; without, it's seen straight on.
function shelfLampSvg(x, y, w, h, depth = 0) {
    const n = v => +v.toFixed(2);
    const shade = n(y + h * .34), r = n(x + w), b = y + h;
    const back = n(r + depth), up = n(depth * .68);
    const shelves = [.58, .8].map(f => n(y + h * f));
    const sides = !depth ? '' : ` M${x} ${y} L${n(x + depth)} ${n(y - up)} H${back} V${n(b - up)} L${r} ${b} M${r} ${y} L${back} ${n(y - up)}
        ${[shade, ...shelves].map(s => `M${r} ${s} L${back} ${n(s - up)}`).join(' ')}`;
    return `
        <rect class="lamp-glow" x="${x - 2}" y="${n(y - up - 2)}" width="${n(w + depth + 4)}" height="${n(shade - y + up + 4)}" rx="2" />
        <path class="lamp-shade" d="M${x} ${y} L${n(x + depth)} ${n(y - up)} H${back} V${n(shade - up)} L${r} ${shade} H${x} Z" />
        <path class="lamp-frame" d="M${x} ${y} H${r} V${b} H${x} Z M${x} ${shade} H${r} ${shelves.map(s => `M${x} ${s} H${r}`).join(' ')}${sides}" />`;
}

// A small potted plant standing on a shelf at y (centred on x): a pot and three leaves
function plantSvg(x, y) {
    return `
        <path class="plant-pot" d="M${x - 1.7} ${y - 2.6} H${x + 1.7} L${x + 1.2} ${y} H${x - 1.2} Z" />
        <path class="plant-leaf" d="M${x} ${y - 2.6} Q${x - 3.2} ${y - 4.2} ${x - 2.6} ${y - 6} Q${x - 0.6} ${y - 4.8} ${x} ${y - 2.6} Z
            M${x} ${y - 2.6} Q${x + 3.2} ${y - 4.2} ${x + 2.6} ${y - 6} Q${x + 0.6} ${y - 4.8} ${x} ${y - 2.6} Z
            M${x} ${y - 2.6} Q${x - 1} ${y - 5.2} ${x} ${y - 6.6} Q${x + 1} ${y - 5.2} ${x} ${y - 2.6} Z" />`;
}

function isCustomIcon(name) {
    return Object.prototype.hasOwnProperty.call(CUSTOM_ICONS, name);
}

// The drawing for a custom icon: lit (on) or in the given color (off, or for a preview)
function customIconHtml(name, on, color = '') {
    const svg = CUSTOM_ICONS[name].svg().trim();
    const style = on ? '' : (color ? ` style="color: ${color}"` : '');
    return svg.replace('<svg class="custom-icon', `<svg${style} class="custom-icon${on ? ' on' : ''}`);
}

// Show an icon (Font Awesome or custom) in a preview element such as the settings' icon button
function setIconPreview(element, name) {
    if (!element) return;
    if (name === 'none') {  // a room with no icon (Rooms): a faint "none" mark in its preview button
        element.innerHTML = '';
        element.className = 'fa-solid fa-ban icon-none';
    } else if (isCustomIcon(name)) {
        element.className = 'custom-icon-preview';
        element.innerHTML = customIconHtml(name, true);
    } else {
        element.innerHTML = '';
        element.className = `fa-solid ${name}`;
    }
}
