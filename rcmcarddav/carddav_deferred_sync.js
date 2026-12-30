/*
 * RCMCardDAV - deferred addressbook sync.
 *
 * Loaded on a page when the plugin is configured with sync_mode=deferred and an addressbook
 * sync is due. The contacts were already rendered from the local cache; this script triggers
 * the sync in the background and lets Roundcube's standard message pipeline report the result
 * (toast). The sync is triggered at most once per page load.
 */
(function () {
    if (window.carddavDeferredSyncFired) {
        return;
    }
    var abookId = (window.rcmail && rcmail.env && rcmail.env.carddavDeferredSync) || null;
    if (!abookId) {
        return;
    }
    window.carddavDeferredSyncFired = true;

    var lock = rcmail.display_message(rcmail.get_label('DeferredSync_msg_inprogress', 'carddav'), 'loading');
    rcmail.http_post('plugin.carddav.DeferredSync', { abookid: abookId }, lock);
})();