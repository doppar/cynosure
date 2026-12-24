<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="[[ csrf_token() ]]">
    <title>Queues - [[ $site ]]</title>
    <script>try { document.documentElement.dataset.theme = localStorage.getItem('cynosure-theme') || 'system'; } catch {}</script>
    <link rel="stylesheet" href="[[ $base ]]/assets/app.css?v=[[ $version ]]">
    <script src="[[ $base ]]/assets/app.js?v=[[ $version ]]" defer></script>
</head>
<body data-base="[[ $base ]]" data-manage="[[ $canManage ? '1' : '' ]]" data-site="[[ $site ]]">
    <div class="cy-shell">
        <aside class="cy-sidebar">
            <a href="[[ $base ]]" class="cy-logo" data-page="">
                <svg viewBox="0 0 157 241" height="26" aria-hidden="true"><path d="M83 0h74v74H83zM83 83h74v74H83zM83 166h74v75H83zM74 83v74H0a74 74 0 0 1 74-74zM0 166h74v75A74 75 0 0 1 0 166z"/></svg>
                <span>Cynosure</span>
            </a>
            <nav class="cy-nav" aria-label="Main">
                <a href="[[ $base ]]" class="cy-nav__link" data-page="">
                    <i data-icon="activity"></i>
                    <span>Overview</span>
                </a>
                <a href="[[ $base ]]/jobs" class="cy-nav__link" data-page="jobs">
                    <i data-icon="list"></i>
                    <span>Jobs</span>
                </a>
                <a href="[[ $base ]]/failed" class="cy-nav__link" data-page="failed">
                    <i data-icon="cross"></i>
                    <span>Failed jobs</span>
                    <b class="cy-count" data-count="failed" hidden></b>
                </a>
                <a href="[[ $base ]]/workers" class="cy-nav__link" data-page="workers">
                    <i data-icon="cpu"></i>
                    <span>Workers</span>
                </a>
                <a href="[[ $base ]]/alerts" class="cy-nav__link" data-page="alerts">
                    <i data-icon="bell"></i>
                    <span>Alerts</span>
                    <b class="cy-count" data-count="alerts" hidden></b>
                </a>
            </nav>
            <div class="cy-sidebar__end">
                <div class="cy-tabs cy-theme" role="group" aria-label="Theme">
                    <button type="button" data-theme-choice="light" aria-label="Light" title="Light"><i data-icon="sun"></i></button>
                    <button type="button" data-theme-choice="dark" aria-label="Dark" title="Dark"><i data-icon="moon"></i></button>
                    <button type="button" data-theme-choice="system" aria-label="Same as system" title="Same as system"><i data-icon="screen"></i></button>
                </div>
                <a href="/" class="cy-nav__link">
                    <i data-icon="leave"></i>
                    <span>Back to [[ $site ]]</span>
                </a>
            </div>
        </aside>
        <main class="cy-main">
            <header class="cy-heading">
                <div>
                    <h1 id="title" tabindex="-1">Overview</h1>
                    <p id="intro"></p>
                </div>
                <button type="button" class="cy-live" id="live" aria-pressed="true" title="Pause or resume the updates">
                    <span id="live-text">Loading…</span>
                </button>
            </header>
            <div id="notice" class="cy-notice" role="alert" hidden></div>
            <div id="view" class="cy-stack"></div>
            <noscript><p class="cy-notice">This page needs JavaScript.</p></noscript>
        </main>
    </div>
    <dialog id="dialog" class="cy-dialog" aria-labelledby="dialog-title"></dialog>
    <div id="toasts" class="cy-toasts" role="status"></div>
    <div id="tip" class="cy-tip" hidden></div>
</body>
</html>
