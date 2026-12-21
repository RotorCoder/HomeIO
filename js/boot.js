// js/boot.js - Page data index.php hands to the scripts, read from JSON blocks (the Content-Security-Policy allows no
// inline JavaScript, so it can't be written into a <script> directly).
//   #homeio-user  -> window.homeioUser: the signed-in user, what they may see (the server enforces it too)
//   #homeio-start -> window.homeioStart: the first page's data, so it draws without waiting for the API
const API_CONFIG = {
    apiProxy: "api-proxy.php"
};
window.homeioUser = JSON.parse(document.getElementById('homeio-user').textContent);
window.homeioStart = JSON.parse(document.getElementById('homeio-start').textContent);
