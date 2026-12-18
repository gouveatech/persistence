<?php

declare(strict_types=1);

use GouveaTech\Mvc\View\RenderContext;

/** @var RenderContext $context */
$notes = $context->get('notes');
if (!is_array($notes)) {
    throw new LogicException('The notes view requires a list of database rows.');
}
?>
<h1>Notes from the scoped DataLayer connection</h1>
<ul>
    <?php foreach ($notes as $note): ?>
        <?php if (is_array($note) && is_string($note['body'] ?? null)): ?>
            <li><?= $context->text($note['body']) ?></li>
        <?php endif ?>
    <?php endforeach ?>
</ul>
