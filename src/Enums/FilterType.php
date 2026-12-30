<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

use Filament\Support\Contracts\HasLabel;
use Padmission\DataLens\Enums\Conditions\BooleanCondition;
use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Enums\Conditions\NumberCondition;
use Padmission\DataLens\Enums\Conditions\SelectCondition;
use Padmission\DataLens\Enums\Conditions\TextCondition;

enum FilterType: string implements HasLabel
{
    case TEXT = 'text';
    case NUMBER = 'number';
    case DATE = 'date';
    case BOOLEAN = 'boolean';
    case SELECT = 'select';
    case AGGREGATE = 'aggregate';
    case CALCULATED_FIELD = 'calculated_field';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::TEXT => __('data-lens::data-lens.enums.filter_type.text'),
            self::NUMBER => __('data-lens::data-lens.enums.filter_type.number'),
            self::DATE => __('data-lens::data-lens.enums.filter_type.date'),
            self::BOOLEAN => __('data-lens::data-lens.enums.filter_type.boolean'),
            self::SELECT => __('data-lens::data-lens.enums.filter_type.select'),
            self::AGGREGATE => __('data-lens::data-lens.enums.filter_type.aggregate'),
            self::CALCULATED_FIELD => __('data-lens::data-lens.enums.filter_type.calculated_field'),
        };
    }

    public function getConditions(): array
    {
        return match ($this) {
            self::TEXT => [
                TextCondition::EQUALS->value => __('data-lens::data-lens.enums.conditions.text.equals'),
                TextCondition::NOT_EQUALS->value => __('data-lens::data-lens.enums.conditions.text.not_equals'),
                TextCondition::CONTAINS->value => __('data-lens::data-lens.enums.conditions.text.contains'),
                TextCondition::NOT_CONTAINS->value => __('data-lens::data-lens.enums.conditions.text.not_contains'),
                TextCondition::STARTS_WITH->value => __('data-lens::data-lens.enums.conditions.text.starts_with'),
                TextCondition::ENDS_WITH->value => __('data-lens::data-lens.enums.conditions.text.ends_with'),
                TextCondition::IS_EMPTY->value => __('data-lens::data-lens.enums.conditions.text.is_empty'),
                TextCondition::IS_NOT_EMPTY->value => __('data-lens::data-lens.enums.conditions.text.is_not_empty'),
            ],
            self::NUMBER => [
                NumberCondition::EQUALS->value => __('data-lens::data-lens.enums.conditions.number.equals'),
                NumberCondition::NOT_EQUALS->value => __('data-lens::data-lens.enums.conditions.number.not_equals'),
                NumberCondition::GREATER_THAN->value => __('data-lens::data-lens.enums.conditions.number.greater_than'),
                NumberCondition::GREATER_THAN_OR_EQUAL->value => __('data-lens::data-lens.enums.conditions.number.greater_than_or_equal'),
                NumberCondition::LESS_THAN->value => __('data-lens::data-lens.enums.conditions.number.less_than'),
                NumberCondition::LESS_THAN_OR_EQUAL->value => __('data-lens::data-lens.enums.conditions.number.less_than_or_equal'),
                NumberCondition::BETWEEN->value => __('data-lens::data-lens.enums.conditions.number.between'),
                NumberCondition::NOT_BETWEEN->value => __('data-lens::data-lens.enums.conditions.number.not_between'),
                NumberCondition::IS_NULL->value => __('data-lens::data-lens.enums.conditions.number.is_null'),
                NumberCondition::IS_NOT_NULL->value => __('data-lens::data-lens.enums.conditions.number.is_not_null'),
            ],
            self::DATE => [
                DateCondition::EQUALS->value => __('data-lens::data-lens.enums.conditions.date.equals'),
                DateCondition::NOT_EQUALS->value => __('data-lens::data-lens.enums.conditions.date.not_equals'),
                DateCondition::BEFORE->value => __('data-lens::data-lens.enums.conditions.date.before'),
                DateCondition::ON_OR_BEFORE->value => __('data-lens::data-lens.enums.conditions.date.on_or_before'),
                DateCondition::AFTER->value => __('data-lens::data-lens.enums.conditions.date.after'),
                DateCondition::ON_OR_AFTER->value => __('data-lens::data-lens.enums.conditions.date.on_or_after'),
                DateCondition::BETWEEN->value => __('data-lens::data-lens.enums.conditions.date.between'),
                DateCondition::NOT_BETWEEN->value => __('data-lens::data-lens.enums.conditions.date.not_between'),
                DateCondition::TODAY->value => __('data-lens::data-lens.enums.conditions.date.today'),
                DateCondition::YESTERDAY->value => __('data-lens::data-lens.enums.conditions.date.yesterday'),
                DateCondition::THIS_WEEK->value => __('data-lens::data-lens.enums.conditions.date.this_week'),
                DateCondition::LAST_WEEK->value => __('data-lens::data-lens.enums.conditions.date.last_week'),
                DateCondition::THIS_MONTH->value => __('data-lens::data-lens.enums.conditions.date.this_month'),
                DateCondition::LAST_MONTH->value => __('data-lens::data-lens.enums.conditions.date.last_month'),
                DateCondition::THIS_YEAR->value => __('data-lens::data-lens.enums.conditions.date.this_year'),
                DateCondition::LAST_YEAR->value => __('data-lens::data-lens.enums.conditions.date.last_year'),
                DateCondition::IN_THE_LAST->value => __('data-lens::data-lens.enums.conditions.date.in_the_last'),
                DateCondition::IN_THE_NEXT->value => __('data-lens::data-lens.enums.conditions.date.in_the_next'),
                DateCondition::IS_NULL->value => __('data-lens::data-lens.enums.conditions.date.is_null'),
                DateCondition::IS_NOT_NULL->value => __('data-lens::data-lens.enums.conditions.date.is_not_null'),
            ],
            self::BOOLEAN => [
                BooleanCondition::IS_TRUE->value => __('data-lens::data-lens.enums.conditions.boolean.is_true'),
                BooleanCondition::IS_FALSE->value => __('data-lens::data-lens.enums.conditions.boolean.is_false'),
                BooleanCondition::IS_NULL->value => __('data-lens::data-lens.enums.conditions.boolean.is_null'),
                BooleanCondition::IS_NOT_NULL->value => __('data-lens::data-lens.enums.conditions.boolean.is_not_null'),
            ],
            self::SELECT => [
                SelectCondition::IN->value => __('data-lens::data-lens.enums.conditions.select.in'),
                SelectCondition::NOT_IN->value => __('data-lens::data-lens.enums.conditions.select.not_in'),
                SelectCondition::IS_NULL->value => __('data-lens::data-lens.enums.conditions.select.is_null'),
                SelectCondition::IS_NOT_NULL->value => __('data-lens::data-lens.enums.conditions.select.is_not_null'),
            ],
            self::AGGREGATE => [
                NumberCondition::EQUALS->value => __('data-lens::data-lens.enums.conditions.aggregate.equals'),
                NumberCondition::NOT_EQUALS->value => __('data-lens::data-lens.enums.conditions.aggregate.not_equals'),
                NumberCondition::GREATER_THAN->value => __('data-lens::data-lens.enums.conditions.aggregate.greater_than'),
                NumberCondition::GREATER_THAN_OR_EQUAL->value => __('data-lens::data-lens.enums.conditions.aggregate.greater_than_or_equal'),
                NumberCondition::LESS_THAN->value => __('data-lens::data-lens.enums.conditions.aggregate.less_than'),
                NumberCondition::LESS_THAN_OR_EQUAL->value => __('data-lens::data-lens.enums.conditions.aggregate.less_than_or_equal'),
                NumberCondition::BETWEEN->value => __('data-lens::data-lens.enums.conditions.aggregate.between'),
                NumberCondition::NOT_BETWEEN->value => __('data-lens::data-lens.enums.conditions.aggregate.not_between'),
            ],
            self::CALCULATED_FIELD => [
                NumberCondition::EQUALS->value => __('data-lens::data-lens.enums.conditions.calculated_field.equals'),
                NumberCondition::NOT_EQUALS->value => __('data-lens::data-lens.enums.conditions.calculated_field.not_equals'),
                NumberCondition::GREATER_THAN->value => __('data-lens::data-lens.enums.conditions.calculated_field.greater_than'),
                NumberCondition::GREATER_THAN_OR_EQUAL->value => __('data-lens::data-lens.enums.conditions.calculated_field.greater_than_or_equal'),
                NumberCondition::LESS_THAN->value => __('data-lens::data-lens.enums.conditions.calculated_field.less_than'),
                NumberCondition::LESS_THAN_OR_EQUAL->value => __('data-lens::data-lens.enums.conditions.calculated_field.less_than_or_equal'),
                NumberCondition::BETWEEN->value => __('data-lens::data-lens.enums.conditions.calculated_field.between'),
                NumberCondition::NOT_BETWEEN->value => __('data-lens::data-lens.enums.conditions.calculated_field.not_between'),
                NumberCondition::IS_NULL->value => __('data-lens::data-lens.enums.conditions.calculated_field.is_null'),
                NumberCondition::IS_NOT_NULL->value => __('data-lens::data-lens.enums.conditions.calculated_field.is_not_null'),
            ],
            default => []
        };
    }
}
