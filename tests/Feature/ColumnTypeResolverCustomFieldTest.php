<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ColumnTypeResolver;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;

it('resolves the type of a custom field from a class name or an instance', function (Contact | string $model): void {
    config()->set('data-lens.integrations.custom_fields', true);
    Log::spy();

    $section = CustomFieldSection::create(['entity_type' => Contact::class, 'code' => 'main', 'name' => 'Main', 'type' => 'section', 'active' => true]);
    CustomField::create(['entity_type' => Contact::class, 'custom_field_section_id' => $section->getKey(), 'code' => 'nickname', 'name' => 'Nickname', 'type' => 'text', 'active' => true]);

    expect(ColumnTypeResolver::resolve($model, 'custom_fields::nickname'))->toBe(ColumnType::TEXT);

    Log::shouldNotHaveReceived('warning');
})->with(['class name' => Contact::class, 'instance' => fn (): Contact => new Contact]);
