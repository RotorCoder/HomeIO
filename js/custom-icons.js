// js/custom-icons.js - Icons HomeIO draws itself, for things the free Font Awesome set has no icon for. Each has a
// Font Awesome-style name (Font Awesome Pro's name where it has one) so it's stored and chosen like any other icon:
// the icon picker lists them first (its HomeIO category), and device cards draw them, lit while the device is on and
// in the card's icon color while it's off (styles.css .custom-icon).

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
    if (isCustomIcon(name)) {
        element.className = 'custom-icon-preview';
        element.innerHTML = customIconHtml(name, true);
    } else {
        element.innerHTML = '';
        element.className = `fa-solid ${name}`;
    }
}
