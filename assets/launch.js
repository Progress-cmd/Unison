// Installed, and already open: something shared to Unison (ManifestController.php), or a shortcut of
// its icon, changes the page as a link does. Loaded again by the browser, it would stop the music.
window.launchQueue?.setConsumer(({ targetURL }) => {
    if (!targetURL) {
        return;
    }

    const target = new URL(targetURL);

    // Just opened: the page is already the right one. The icon alone brings Unison back as it was.
    if (target.href !== window.location.href && target.pathname !== '/') {
        window.Turbo.visit(target.href);
    }
});
