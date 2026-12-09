<?php declare(strict_types=1); ?>
<section class="bp-post-comments" id="bp-comments" aria-labelledby="bp-comments-title">
    <h2 id="bp-comments-title">Comments<?= $count > 0 ? ' (' . $count . ')' : '' ?></h2>
    <?php if ($visible === []): ?>
        <p>No comments yet.</p>
    <?php else: ?>
        <ul class="bp-comment-list" role="list">
            <?php foreach ($visible as $comment): ?>
                <li>
                    <p><strong><?= bp_esc($comment['name']) ?></strong>
                        <time datetime="<?= bp_attr($comment['created_at']) ?>"><?= bp_esc(bp_date($comment['created_at'], $site)) ?></time></p>
                    <p class="bp-comment-text"><?= bp_esc($comment['body']) ?></p>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if ($expanded): ?>
        <?php if ($lastPage > 1): ?>
            <nav class="bp-comment-pagination" aria-label="Comment pages">
                <?php if ($page > 1): ?><a href="<?= bp_attr($pageUrl($page - 1)) ?>">Newer comments</a><?php endif; ?>
                <span>Page <?= $page ?> of <?= $lastPage ?></span>
                <?php if ($page < $lastPage): ?><a href="<?= bp_attr($pageUrl($page + 1)) ?>">Older comments</a><?php endif; ?>
            </nav>
        <?php endif; ?>
        <h3>Leave a comment</h3>
        <?php if ($sent): ?><p role="status">Your comment was submitted for moderation.</p><?php endif; ?>
        <?php if ($error !== ''): ?><p id="bp-comment-error" class="bp-error" tabindex="-1" autofocus><?= bp_esc($error) ?></p><?php endif; ?>
        <p id="bp-comment-help">Your display name and comment will appear publicly after approval.</p>
        <form class="bp-comment-form" method="post" action="<?= bp_attr(bp_url($discussionPath)) ?>"
              aria-describedby="bp-comment-help<?= $error !== '' ? ' bp-comment-error' : '' ?>">
            <?= $csrfField ?>
            <input type="hidden" name="comment_form" value="<?= bp_attr($formId) ?>">
            <div hidden><label>Website <input type="text" name="comment_website" tabindex="-1" autocomplete="off"></label></div>
            <label for="bp-comment-name">Display name</label>
            <input id="bp-comment-name" name="comment_name" autocomplete="nickname" maxlength="<?= $nameLimit ?>" value="<?= bp_attr($name) ?>" required>
            <label for="bp-comment-body">Comment</label>
            <textarea id="bp-comment-body" name="comment_body" rows="5" maxlength="<?= $bodyLimit ?>" required><?= bp_esc($body) ?></textarea>
            <button class="bp-button" type="submit">Submit comment</button>
        </form>
    <?php else: ?>
        <p><a href="<?= bp_attr(bp_url($discussionPath . '#bp-comments')) ?>">
            <?= $count > count($visible) ? 'View all comments and join the discussion' : 'Leave a comment' ?>
        </a></p>
    <?php endif; ?>
</section>
