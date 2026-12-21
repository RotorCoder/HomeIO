// js/stepup-page.js - auth.php authStepUpPage(): ask "Confirm it's you" (js/reauth.js), then reload this page, or go to
// the cancel address (data-cancel on <body>) if they cancel.
reauthPrompt().then(ok => {
    if (ok) location.reload();
    else location.href = document.body.dataset.cancel || 'index.php';
});
