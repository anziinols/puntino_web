<?php
/**
 * The AI chat on every page (public/js/chat.js, Chat controller). Included by main_template for signed-in users.
 * It answers from racing data: the page shown (not on admin pages) and the racing feed.
 * On the form guide its panel is part of the page (#chatDock there), with the saved chat of the race; the button brings it beside the page.
 */
$chatOff   = \App\Libraries\ChatService::unavailableReason();
$adminPage = (bool) preg_match('#^admin(/|$)#', trim(uri_string(), '/'));
$racePage  = trim(uri_string(), '/') === 'form-guide';
[$title, $about, $hello, $suggest] = match (true) {
    $racePage  => ['Chat about this race', 'Saved with this race: everyone who opens it sees the chat', 'Hi! Ask me anything about this race: I see its whole form guide. Try one of these:',
        ['Sum up this race', 'What speaks for and against our first 3?', 'Which runner could upset them?']],
    default    => ['Racing assistant', $adminPage ? 'Racing data only (this system page is not shared)' : 'Sees this page and the racing feed',
        "Hi! Ask me about this page, or today's meetings and races. Try one of these:", ["Summarise what's on this page", 'What meetings are on today?']],
};
?>
<div class="chat" id="chat" data-chat-url="<?= esc(site_url('chat'), 'attr') ?>" data-race-url="<?= esc(site_url('chat/race'), 'attr') ?>" data-answer-url="<?= esc(site_url('chat/answer'), 'attr') ?>" data-share-page="<?= $adminPage ? '0' : '1' ?>">
    <button type="button" class="chat-fab" id="chatOpen" aria-expanded="false" aria-controls="chatPanel" title="Ask the racing assistant">
        <svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zm3 6.5a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zm5 0a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zm5 0a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3z" transform="translate(0 1)"/></svg>
        <span class="sr-only">Ask the racing assistant</span>
    </button>

    <section class="chat-panel" id="chatPanel" role="dialog" aria-label="Racing assistant chat" hidden>
        <header class="chat-head">
            <div>
                <strong><?= $title ?></strong>
                <small id="chatAbout"><?= $about ?></small>
            </div>
            <?php if (! $racePage): // a saved chat is not started over ?>
                <button type="button" class="chat-icon" id="chatClear" title="New conversation" aria-label="New conversation">＋</button>
            <?php endif; ?>
            <button type="button" class="chat-icon" id="chatClose" title="Close" aria-label="Close chat">✕</button>
        </header>

        <div class="chat-log" id="chatLog" aria-live="polite">
            <div class="chat-msg chat-msg-bot chat-hello"><?= $hello ?></div>
            <div class="chat-suggest" id="chatSuggest">
                <?php foreach ($suggest as $question): ?>
                    <button type="button"><?= $question ?></button>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ($chatOff !== null): ?>
            <p class="chat-off"><?= esc($chatOff) ?></p>
        <?php else: ?>
            <form class="chat-form" id="chatForm">
                <textarea id="chatInput" rows="1" placeholder="Ask about races and results…" aria-label="Your question" required></textarea>
                <button type="submit" class="chat-send" aria-label="Send">➤</button>
            </form>
        <?php endif; ?>
    </section>
</div>
<?php /* marked 18.4.4 and DOMPurify 3.5.2: Markdown answers to safe HTML */ ?>
<script src="<?= asset_url('public/js/lib/marked.umd.js') ?>"></script>
<script src="<?= asset_url('public/js/lib/purify.min.js') ?>"></script>
<script src="<?= asset_url('public/js/chat.js') ?>"></script>
