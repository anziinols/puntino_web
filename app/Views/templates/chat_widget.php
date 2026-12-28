<?php
/**
 * The AI chat on every page (public/js/chat.js, Chat controller). Included by main_template for signed-in users.
 * It answers from racing data: the page shown (not on admin pages) and the racing feed.
 */
$chatOff   = \App\Libraries\ChatService::unavailableReason();
$adminPage = (bool) preg_match('#^admin(/|$)#', trim(uri_string(), '/'));
?>
<div class="chat" id="chat" data-chat-url="<?= esc(site_url('chat'), 'attr') ?>" data-share-page="<?= $adminPage ? '0' : '1' ?>">
    <button type="button" class="chat-fab" id="chatOpen" aria-expanded="false" aria-controls="chatPanel" title="Ask the racing assistant">
        <svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zm3 6.5a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zm5 0a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zm5 0a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3z" transform="translate(0 1)"/></svg>
        <span class="sr-only">Ask the racing assistant</span>
    </button>

    <section class="chat-panel" id="chatPanel" role="dialog" aria-label="Racing assistant chat" hidden>
        <header class="chat-head">
            <div>
                <strong>Racing assistant</strong>
                <small><?= $adminPage ? 'Racing data only (this system page is not shared)' : 'Sees this page and the racing feed' ?></small>
            </div>
            <button type="button" class="chat-icon" id="chatClear" title="New conversation" aria-label="New conversation">↺</button>
            <button type="button" class="chat-icon" id="chatClose" title="Close" aria-label="Close chat">✕</button>
        </header>

        <div class="chat-log" id="chatLog" aria-live="polite">
            <div class="chat-msg chat-msg-bot">Hi! Ask me about this page, or today's meetings and races. Try one of these:</div>
            <div class="chat-suggest" id="chatSuggest">
                <button type="button">Summarise what's on this page</button>
                <button type="button">What meetings are on today?</button>
            </div>
        </div>

        <?php if ($chatOff !== null): ?>
            <p class="chat-off"><?= esc($chatOff) ?></p>
        <?php else: ?>
            <form class="chat-form" id="chatForm">
                <textarea id="chatInput" rows="1" maxlength="1000" placeholder="Ask about races and results…" aria-label="Your question" required></textarea>
                <button type="submit" class="chat-send" aria-label="Send">➤</button>
            </form>
        <?php endif; ?>
    </section>
</div>
<?php /* marked 18.4.4 and DOMPurify 3.5.2: Markdown answers to safe HTML */ ?>
<script src="<?= asset_url('public/js/lib/marked.umd.js') ?>"></script>
<script src="<?= asset_url('public/js/lib/purify.min.js') ?>"></script>
<script src="<?= asset_url('public/js/chat.js') ?>"></script>
