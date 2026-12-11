<?php
declare(strict_types=1);

use Batoi\Press\Application\ContactController;
use Batoi\Press\Application\Recaptcha;

$contact ??= [];
$values = $contact['values'] ?? [];
$errors = $contact['errors'] ?? [];
$fieldError = static function (string $name) use ($errors): string {
    return isset($errors[$name]) ? '<span id="bp-contact-error-' . $name . '">' . bp_esc($errors[$name]) . '</span>' : '';
};
$attributes = static function (string $name) use ($errors): string {
    return ' name="' . $name . '" maxlength="' . ContactController::LIMITS[$name] . '"'
        . (isset($errors[$name]) ? ' aria-invalid="true" aria-describedby="bp-contact-error-' . $name . '"' : '');
};
?>
<article class="bp-page bp-contact-page">
    <?php echo $page['body'] ?? ''; ?>
    <?php echo ContactController::feedback($contact); ?>
    <form class="bp-contact-form" method="post" action="<?php echo bp_attr(bp_url('/contact/submit')); ?>">
        <input type="hidden" name="contact_page" value="<?php echo bp_attr((string)($page['slug'] ?? 'contact')); ?>">
        <div class="bp-field-grid">
            <div><label for="bp-contact-name"><span>Name <span aria-hidden="true">*</span></span></label>
                <input id="bp-contact-name" type="text" autocomplete="name" required<?php echo $attributes('name'); ?> value="<?php echo bp_attr($values['name'] ?? ''); ?>">
                <?php echo $fieldError('name'); ?></div>
            <div><label for="bp-contact-email"><span>Email <span aria-hidden="true">*</span></span></label>
                <input id="bp-contact-email" type="email" autocomplete="email" required<?php echo $attributes('email'); ?> value="<?php echo bp_attr($values['email'] ?? ''); ?>">
                <?php echo $fieldError('email'); ?></div>
        </div>
        <div><label for="bp-contact-subject">Subject</label>
            <input id="bp-contact-subject" type="text"<?php echo $attributes('subject'); ?> value="<?php echo bp_attr($values['subject'] ?? ''); ?>">
            <?php echo $fieldError('subject'); ?></div>
        <div><label for="bp-contact-message"><span>Message <span aria-hidden="true">*</span></span></label>
            <textarea id="bp-contact-message" rows="8" required<?php echo $attributes('message'); ?>><?php echo bp_esc($values['message'] ?? ''); ?></textarea>
            <?php echo $fieldError('message'); ?></div>
        <label class="bp-honeypot" aria-hidden="true">Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
        <?php echo Recaptcha::markup($contact, 'contact'); ?>
        <p>Fields marked * are required.</p>
        <button class="bp-button" type="submit">Send message</button>
    </form>
</article>
