// js/logout.js - After signing out (logout.php): clear what the old login system kept in browser storage, then go to
// the sign-in page after 3 seconds.
['homeio_username', 'homeio_token', 'homeio_login_time'].forEach(key => {
    localStorage.removeItem(key);
    sessionStorage.removeItem(key);
});
setTimeout(() => { window.location.href = 'login.php'; }, 3000);
