<?php if (! empty($enabled) && $this->user->getId()): ?>
<div id="realtime-config" hidden
     data-ticket-url="<?= $this->url->href('TicketController', 'ticket', ['plugin' => 'Realtime']) ?>"
     data-csrf="<?= $this->app->getToken()->getReusableCSRFToken() ?>"
     data-base="<?= $this->text->e($base) ?>"
     data-mode="<?= $this->text->e($mode) ?>"></div>
<?php endif ?>
