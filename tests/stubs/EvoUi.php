<?php

namespace EvoUI\Support;

// The part of evo-ui's ManagerContext that Support\Manager::theme() uses. Only with the `evo::` views is evo-ui "installed".
if (!class_exists(ManagerContext::class)) {
    class ManagerContext
    {
        public static string $theme = 'evolight';

        public function theme(): string
        {
            return self::$theme;
        }

        public function themeMode(?string $theme = null): string
        {
            return in_array($theme ?: self::$theme, ['evodark', 'evodarkness'], true) ? 'dark' : 'light';
        }

        public function themeClasses(?string $theme = null): string
        {
            return $this->themeMode($theme);
        }
    }
}
