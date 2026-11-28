<?php

namespace Tests\Feature\Web;

use Tests\Feature\Core\CoreTestCase;

class TmpT28Probe3Test extends CoreTestCase
{
    public function test_tmp3_the_pin_of_the_vue_component_is_weak(): void
    {
        $show = (string) file_get_contents(resource_path('js/Pages/Complexes/Show.vue'));

        $pin = function (string $content): bool {
            return str_contains($content, 'modules')
                && str_contains($content, 'complexes.modules.toggle')
                && str_contains($content, 'props.canManageModules');
        };

        $mutations = [
            'the button does not call the action' => str_replace('@click="toggleModule(module)"', '@click="noop(module)"', $show),
            'the action sends no state at all' => str_replace("{ enabled: module.enabled ? 0 : 1 }", '{}', $show),
            'the action always enables' => str_replace("{ enabled: module.enabled ? 0 : 1 }", '{ enabled: 1 }', $show),
            'the action always disables' => str_replace("{ enabled: module.enabled ? 0 : 1 }", '{ enabled: 0 }', $show),
            'the core modules get a button too' => str_replace('<span v-if="module.core"', '<span v-if="false"', $show),
            'the gate of the button is gone' => str_replace('v-else-if="!props.canManageModules"', 'v-else-if="false"', $show),
            'the action is never called from the template' => str_replace('toggleModule(module)', 'noop(module)', $show),
        ];

        $out = [];
        foreach ($mutations as $label => $mutated) {
            $out[] = ($pin($mutated) ? 'PIN VERDE (no detecta)' : 'pin rojo (detecta)') . " -> {$label}";
        }

        fwrite(STDERR, "\n[i3 pin del componente]\n  " . implode("\n  ", $out) . "\n");
        $this->assertTrue(true);
    }
}
