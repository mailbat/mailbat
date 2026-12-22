<?php

use App\Enums\Permission;
use App\Livewire\Toast;
use App\Models\CustomField;
use Illuminate\Support\Facades\Blade;
use Livewire\Component;
use Livewire\Livewire;

test('the app and the auth layouts have the toast, in the top right corner by default', function () {
    $this->actingAs(superAdmin());

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSeeHtml('data-test="toast-region"')
        ->assertDontSeeHtml('<ui-toast');

    $this->post('/logout');
    $this->get(route('login'))->assertOk()->assertSeeHtml('data-test="toast-region"');
});

test('the toast component sits in the top right corner unless told otherwise', function (string $position, array $classes) {
    $html = Blade::render('<x-toast :position="$position" />', ['position' => $position]);

    foreach ($classes as $class) {
        expect($html)->toContain($class);
    }
})->with([
    'default' => ['top-right', ['top-0 end-0', 'fixed']],
    'top left' => ['top-left', ['top-0 start-0']],
    'bottom right' => ['bottom-right', ['bottom-0 end-0']],
    'unknown falls back' => ['nowhere', ['top-0 end-0']],
]);

test('the toast component renders without a position argument in the top right', function () {
    expect(Blade::render('<x-toast />'))->toContain('top-0 end-0')->toContain('x-on:toast.window');
});

test('the Toast class sends the toast event of the component with the variant', function (string $method, string $variant) {
    Livewire::test(new class extends Component
    {
        public string $method = '';

        public function fire(): void
        {
            Toast::{$this->method}('Saved.', heading: 'Done');
        }

        public function render(): string
        {
            return '<div></div>';
        }
    })
        ->set('method', $method)
        ->call('fire')
        ->assertDispatched('toast', variant: $variant, text: 'Saved.', heading: 'Done', duration: Toast::DEFAULT_DURATION);
})->with([
    ['success', 'success'],
    ['danger', 'danger'],
    ['warning', 'warning'],
    ['info', 'info'],
]);

test('a page action shows its message with the toast', function () {
    $this->actingAs(userWithPermissions(Permission::FieldsCreate));

    Livewire::test('pages::custom-fields.form-page')
        ->set('label', 'Város')
        ->set('key', 'city')
        ->call('save')
        ->assertDispatched('toast', variant: 'success', text: __('custom_fields.messages.created'));

    expect(CustomField::count())->toBe(1);
});

test('no page uses the Flux toast any more', function () {
    $offenders = [];

    foreach ([base_path('resources/views'), base_path('app')] as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            $contents = (string) file_get_contents($file->getPathname());

            if (str_contains($contents, 'Flux::toast') || str_contains($contents, '<flux:toast')) {
                $offenders[] = $file->getPathname();
            }
        }
    }

    expect($offenders)->toBe([]);
});
