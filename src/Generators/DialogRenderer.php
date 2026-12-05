<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Generators;

final class DialogRenderer
{
    public static function indexContent(string $content): string
    {
        $contents = BladeIndentation::apply('    ' . $content, '    ');

        return <<<BLADE
<div x-data="{
        pending: null,
        async openDialog(button, id, load) {
            if (this.pending) return;
            this.pending = button;
            try { await load(); }
            catch { id += '-load-failure'; }
            this.pending = null;
            await \$nextTick();
            if (!button.isConnected) return;
            button.focus({ preventScroll: true });
            \$dispatch('dialog:show', { id });
        }
    }">
{$contents}
    </div>
BLADE;
    }

    public static function triggerButton(string $tag, string $id, string $action, string $icon, string $size, string $variant, string $appearance, string $attributes, string $label = ''): string
    {
        return <<<BLADE
<{$tag}button {$attributes} {$appearance} size="{$size}" icon="heroicon-o-{$icon}" variant="{$variant}"
    x-bind:class="{ 'sir-button--loading': pending === \$el }"
    x-on:click="openDialog(\$el, '{$id}', () => {$action})">{$label}</{$tag}button>
BLADE;
    }

    public static function closeAttribute(string $method): string
    {
        return "x-on:dialog:close.self=\"if (!['replaced', 'api', 'navigation', 'removed'].includes(\$event.detail.reason)) \$wire.{$method}()\"";
    }

    public static function failureAlert(string $tag, string $id): string
    {
        return <<<BLADE
<{$tag}alert id="{$id}-load-failure" variant="danger" :title="__('sirius-crud.failed')" :text="__('sirius-crud.dialog_load_failed')" :closable="true" />
BLADE;
    }
}
