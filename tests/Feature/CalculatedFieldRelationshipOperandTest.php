<?php

declare(strict_types=1);

use Padmission\DataLens\Columns\Form\CalculatedFieldConfigAction;
use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\CalculatedFieldQueryModifier;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\Country;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\OrderItem;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;

/**
 * Reproduces the failure of a Users report whose calculated column multiplied
 * a relationship field:
 *
 *   SQLSTATE[42S22]: Unknown column 'currentOrder.total' in 'field list'
 *   select `users`.*, ((`currentOrder`.`total`)) * (2) as calculated_...
 *   from `users` where ...
 *
 * `buildRelationshipReference()` emitted an identifier qualified by the
 * *relation name*, which is never joined into the query. The operand picker
 * (`CalculatedFieldConfigAction::buildColumnKey()`) offers exactly these
 * `{relationship}.{field}` keys, so the shape is supported by the UI and has
 * never been expressible in SQL.
 */
describe('Calculated field referencing a relationship field', function () {
    beforeEach(function () {
        $this->user = User::factory()->create(['weight' => 12.50]);

        // Deliberately ordered so that only a relation-aware sub-query lands on
        // the right row: the highest id is NOT active, the first row is not
        // active either, and there are two active candidates.
        Order::factory()->create(['user_id' => $this->user->id, 'status' => 'pending', 'total' => 999.00]);
        Order::factory()->create(['user_id' => $this->user->id, 'status' => 'active', 'total' => 100.00]);
        $this->currentOrder = Order::factory()->create(['user_id' => $this->user->id, 'status' => 'active', 'total' => 50.00]);
        Order::factory()->create(['user_id' => $this->user->id, 'status' => 'pending', 'total' => 1.00]);
    });

    test('a HasOne-of-many operand executes and resolves the relation constraints', function () {
        $relationshipColumn = [
            'field' => 'total',
            'label' => 'Current Order Total',
            'relationship' => 'currentOrder',
            'classification' => ColumnClassification::SIMPLE->value,
        ];

        // The operand string the UI persists for a relationship column.
        $operandKey = invade(new CalculatedFieldConfigAction)->buildColumnKey($relationshipColumn);

        expect($operandKey)->toBe('currentOrder.total');

        $report = CustomReport::factory()->create([
            'data_model' => User::class,
            'columns' => [
                new ColumnData(
                    field: 'total',
                    label: 'Current Order Total',
                    type: ColumnType::NUMBER,
                    relationship: 'currentOrder',
                    classification: ColumnClassification::SIMPLE,
                ),
                new ColumnData(
                    field: 'double_current_order',
                    label: 'Double Current Order',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: $operandKey,
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = User::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        // Executing is the point: this threw 42S22 in production.
        $row = $query->where('users.id', $this->user->id)->first();

        expect($row)->not->toBeNull();

        // 50.00 is the *current* order (max id among active), not the first row
        // (999.00), not the first active row (100.00), and not the highest id
        // overall (1.00). Any of those means the relation constraints were lost.
        expect((float) $row->calculated_double_current_order)->toBe(100.0);

        // The bare relation-qualified identifier must be gone.
        expect($query->toSql())->not->toContain('`currentOrder`.`total`');
    });

    test('two relationship operands keep their own bindings', function () {
        // Relationship operands only started carrying bindings when they became
        // sub-queries, so this is the first expression shape that can transpose
        // one operand's constraint onto the other.
        $report = CustomReport::factory()->create([
            'data_model' => User::class,
            'columns' => [
                new ColumnData(field: 'total', label: 'Current', type: ColumnType::NUMBER, relationship: 'currentOrder', classification: ColumnClassification::SIMPLE),
                new ColumnData(field: 'total', label: 'Pending', type: ColumnType::NUMBER, relationship: 'pendingOrder', classification: ColumnClassification::SIMPLE),
                new ColumnData(
                    field: 'order_gap',
                    label: 'Order Gap',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'currentOrder.total',
                        operation: CalculatedFieldOperation::SUBTRACT,
                        rightOperand: 'pendingOrder.total',
                        leftOperandType: 'column',
                        rightOperandType: 'column',
                    ),
                ),
            ],
        ]);

        $query = User::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        $row = $query->where('users.id', $this->user->id)->first();

        // current (max id where active) = 50.00, pending (max id where pending) = 1.00.
        // Swapped bindings would give 1.00 - 50.00 = -49.0.
        expect((float) $row->calculated_order_gap)->toBe(49.0);
    });

    test('a to-many operand degrades to NULL instead of emitting invalid SQL', function () {
        $report = CustomReport::factory()->create([
            'data_model' => User::class,
            'columns' => [
                new ColumnData(field: 'total', label: 'Order Total', type: ColumnType::NUMBER, relationship: 'orders', classification: ColumnClassification::SIMPLE),
                new ColumnData(
                    field: 'double_orders',
                    label: 'Double Orders',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'orders.total',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = User::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        $row = $query->where('users.id', $this->user->id)->first();

        expect($row)->not->toBeNull();
        expect($row->calculated_double_orders)->toBeNull();
    });

    test('a nested to-one relationship operand resolves through each hop', function () {
        OrderItem::create([
            'order_id' => $this->currentOrder->id,
            'name' => 'Widget',
            'quantity' => 1,
            'price' => 9.99,
        ]);

        $report = CustomReport::factory()->create([
            'data_model' => OrderItem::class,
            'columns' => [
                new ColumnData(
                    field: 'weight',
                    label: 'Buyer Weight',
                    type: ColumnType::NUMBER,
                    relationship: 'order.user',
                    classification: ColumnClassification::SIMPLE,
                ),
                new ColumnData(
                    field: 'double_nested_weight',
                    label: 'Double Nested Weight',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'order.user.weight',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = OrderItem::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        $row = $query->where('order_items.order_id', $this->currentOrder->id)->first();

        expect($row)->not->toBeNull();
        // user.weight is 12.50 — a NULL lock-in or broken hop yields null/0, not 25.
        expect((float) $row->calculated_double_nested_weight)->toBe(25.0);
    });

    test('a MorphTo operand degrades to NULL rather than self-referencing the parent table', function () {
        $target = PayableTargetA::create(['name' => 'Acme', 'email' => 'acme@example.test']);
        $payable = Payable::create([
            'amount' => 10.00,
            'payeeable_type' => PayableTargetA::class,
            'payeeable_id' => $target->id,
        ]);

        $report = CustomReport::factory()->create([
            'data_model' => Payable::class,
            'columns' => [
                new ColumnData(field: 'name', label: 'Payee', type: ColumnType::TEXT, relationship: 'payeeable', classification: ColumnClassification::SIMPLE),
                new ColumnData(
                    field: 'morph_calc',
                    label: 'Morph Calc',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'payeeable.name',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = Payable::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        $row = $query->where('payables.id', $payable->id)->first();

        expect($row)->not->toBeNull();
        expect($row->calculated_morph_calc)->toBeNull();
        expect($query->toSql())->not->toContain('`payeeable`.`name`');
    });

    test('a BelongsTo operand executes and resolves the parent row', function () {
        $report = CustomReport::factory()->create([
            'data_model' => Order::class,
            'columns' => [
                new ColumnData(
                    field: 'weight',
                    label: 'Buyer Weight',
                    type: ColumnType::NUMBER,
                    relationship: 'user',
                    classification: ColumnClassification::SIMPLE,
                ),
                new ColumnData(
                    field: 'double_buyer_weight',
                    label: 'Double Buyer Weight',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'user.weight',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = Order::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        $row = $query->where('orders.id', $this->currentOrder->id)->first();

        expect($row)->not->toBeNull();
        expect((float) $row->calculated_double_buyer_weight)->toBe(25.0);
        expect($query->toSql())->not->toContain('`user`.`weight`');
    });

    test('legacy field binding is cleared when an unbound same-named base column overwrites the map', function () {
        // currentOrder.id writes binding-bearing SQL under legacy key "id".
        // A later base "id" overwrites the mapping with unbound SQL — its
        // mappingBindings entry must be cleared or the calculated operand
        // "id" attaches the relationship subquery bindings to a bare column.
        $report = CustomReport::factory()->create([
            'data_model' => User::class,
            'columns' => [
                new ColumnData(
                    field: 'id',
                    label: 'Current Order Id',
                    type: ColumnType::NUMBER,
                    relationship: 'currentOrder',
                    classification: ColumnClassification::SIMPLE,
                ),
                new ColumnData(
                    field: 'id',
                    label: 'User Id',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE,
                ),
                new ColumnData(
                    field: 'legacy_id_double',
                    label: 'Legacy Id Double',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'id',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = User::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        $row = $query->where('users.id', $this->user->id)->first();

        expect($row)->not->toBeNull();
        expect((float) $row->calculated_legacy_id_double)->toBe((float) $this->user->id * 2);
    });

    test('a constrained non-ofMany HasOne operand keeps relation query wheres', function () {
        // `activeOrder` has no ordering, so leave exactly one active row: with
        // two, both Eloquent and the report pick an arbitrary one and the test
        // could only assert a set of acceptable answers.
        Order::query()
            ->where('status', 'active')
            ->whereKeyNot($this->currentOrder->id)
            ->delete();

        $report = CustomReport::factory()->create([
            'data_model' => User::class,
            'columns' => [
                new ColumnData(
                    field: 'total',
                    label: 'Active Order Total',
                    type: ColumnType::NUMBER,
                    relationship: 'activeOrder',
                    classification: ColumnClassification::SIMPLE,
                ),
                new ColumnData(
                    field: 'double_active_order',
                    label: 'Double Active Order',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'activeOrder.total',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = User::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        $row = $query->where('users.id', $this->user->id)->first();

        expect($row)->not->toBeNull();
        // The only active order is 50.00. Dropping the status where would let
        // the pending 999.00 through, so an exact assertion fences it.
        expect((float) $row->calculated_double_active_order)->toBe(100.0);
    });

    test('a closure constraint that qualifies its column is requalified to the alias', function () {
        Order::query()
            ->where('status', 'active')
            ->whereKeyNot($this->currentOrder->id)
            ->delete();

        $report = CustomReport::factory()->create([
            'data_model' => User::class,
            'columns' => [
                new ColumnData(
                    field: 'total',
                    label: 'Qualified Active Order Total',
                    type: ColumnType::NUMBER,
                    relationship: 'qualifiedActiveOrder',
                    classification: ColumnClassification::SIMPLE,
                ),
                new ColumnData(
                    field: 'qualified_active_total',
                    label: 'Qualified Active Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'qualifiedActiveOrder.total',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = User::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        // The closure where lives in a `Nested` entry whose child Builder is
        // not a string, so a shallow requalifier leaves `orders`.`status` in a
        // sub-query whose FROM is `orders as dl_fb_0`.
        expect($query->toSql())->not->toMatch('/`orders`\.`status`/');

        // And it must still execute rather than 500 with an unknown column.
        $row = $query->where('users.id', $this->user->id)->first();

        expect($row)->not->toBeNull();
        expect((float) $row->calculated_qualified_active_total)->toBe(100.0);
    });

    test('a self-referential BelongsTo operand selects from the aliased related row', function () {
        $parent = Contact::create(['name' => 'Parent Name']);
        $child = Contact::create(['name' => 'Child Name', 'parent_id' => $parent->id]);

        $report = CustomReport::factory()->create([
            'data_model' => Contact::class,
            'columns' => [
                new ColumnData(
                    field: 'id',
                    label: 'Parent Id',
                    type: ColumnType::NUMBER,
                    relationship: 'parent',
                    classification: ColumnClassification::SIMPLE,
                ),
                new ColumnData(
                    field: 'parent_id_double',
                    label: 'Parent Id Double',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'parent.id',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = Contact::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        $row = $query->where('contacts.id', $child->id)->first();

        expect($row)->not->toBeNull();
        // Selecting the outer contacts.id (self-relation alias bug) would yield
        // child.id * 2, not parent.id * 2.
        expect((float) $row->calculated_parent_id_double)->toBe((float) $parent->id * 2);
        expect((float) $row->calculated_parent_id_double)->not->toBe((float) $child->id * 2);
    });

    test('a morph-branch operand resolves the declared target value', function () {
        $target = PayableTargetA::create(['name' => 'Acme', 'email' => 'acme@example.test']);
        $payable = Payable::create([
            'amount' => 10.00,
            'payeeable_type' => PayableTargetA::class,
            'payeeable_id' => $target->id,
        ]);

        $encoded = RelationshipPathSegment::encodeSegment('payeeable', PayableTargetA::class);

        $report = CustomReport::factory()->create([
            'data_model' => Payable::class,
            'columns' => [
                new ColumnData(
                    field: 'id',
                    label: 'Payee A Id',
                    type: ColumnType::NUMBER,
                    relationship: $encoded,
                    classification: ColumnClassification::SIMPLE,
                ),
                new ColumnData(
                    field: 'morph_branch_calc',
                    label: 'Morph Branch Calc',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: $encoded . '.id',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = Payable::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        $row = $query->where('payables.id', $payable->id)->first();

        expect($row)->not->toBeNull();
        expect((float) $row->calculated_morph_branch_calc)->toBe((float) $target->id * 2);
        expect($query->toSql())->not->toContain('@');
    });

    test('an ordered HasOne operand resolves the row Eloquent resolves', function () {
        $report = CustomReport::factory()->create([
            'data_model' => User::class,
            'columns' => [
                new ColumnData(
                    field: 'total',
                    label: 'Cheapest Order Total',
                    type: ColumnType::NUMBER,
                    relationship: 'cheapestOrder',
                    classification: ColumnClassification::SIMPLE,
                ),
                new ColumnData(
                    field: 'cheapest_order_double',
                    label: 'Cheapest Order Double',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'cheapestOrder.total',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = User::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        $row = $query->where('users.id', $this->user->id)->first();

        // Ascending order puts 1.00 first; the fixture stores 999.00 first.
        // Dropping the relation's ordering leaves a bare `limit 1` and reports
        // 1998.00 instead — the report disagreeing with the model.
        expect((float) $row->calculated_cheapest_order_double)
            ->toBe((float) $this->user->cheapestOrder->total * 2)
            ->toBe(2.0);
    });

    test('a global scope on the related model constrains the operand', function () {
        $report = CustomReport::factory()->create([
            'data_model' => User::class,
            'columns' => [
                new ColumnData(
                    field: 'total',
                    label: 'Scoped Order Total',
                    type: ColumnType::NUMBER,
                    relationship: 'scopedOrder',
                    classification: ColumnClassification::SIMPLE,
                ),
                new ColumnData(
                    field: 'scoped_order_double',
                    label: 'Scoped Order Double',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'scopedOrder.total',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = User::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        $row = $query->where('users.id', $this->user->id)->first();

        // ScopedOrder hides everything that is not active, so the cheapest
        // *active* order (50.00) wins. A sub-query built without global scopes
        // sees the pending 1.00 and reports 2.00.
        expect((float) $row->calculated_scoped_order_double)
            ->toBe((float) $this->user->scopedOrder->total * 2)
            ->toBe(100.0);
    });

    test('a nested path ending in a one-of-many hop resolves the row the relation picks', function () {
        $report = CustomReport::factory()->create([
            'data_model' => Order::class,
            'columns' => [
                new ColumnData(
                    field: 'total',
                    label: 'Buyer Current Order Total',
                    type: ColumnType::NUMBER,
                    relationship: 'user.currentOrder',
                    classification: ColumnClassification::SIMPLE,
                ),
                new ColumnData(
                    field: 'nested_of_many_double',
                    label: 'Nested OfMany Double',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'user.currentOrder.total',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = Order::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        $row = $query->where('orders.id', $this->currentOrder->id)->first();

        expect($row)->not->toBeNull();
        // A bare `limit 1` would have reported the *pending* 999.00 as this buyer's
        // current order, and a plain newest-first order the pending 1.00.
        expect((float) $row->calculated_nested_of_many_double)->toBe(100.0);
    });

    test('a HasOneThrough operand executes and resolves the related value', function () {
        $country = Country::create(['name' => 'Testland', 'code' => 'TL']);
        $this->user->update(['country_id' => $country->id]);

        $primary = Post::create(['title' => 'Only Post', 'content' => 'y', 'user_id' => $this->user->id]);

        $report = CustomReport::factory()->create([
            'data_model' => Country::class,
            'columns' => [
                new ColumnData(
                    field: 'id',
                    label: 'Latest Post Id',
                    type: ColumnType::NUMBER,
                    relationship: 'primaryPost',
                    classification: ColumnClassification::SIMPLE,
                ),
                new ColumnData(
                    field: 'primary_post_id_double',
                    label: 'Latest Post Id Double',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'primaryPost.id',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                    ),
                ),
            ],
        ]);

        $query = Country::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);

        $row = $query->where('countries.id', $country->id)->first();

        expect($row)->not->toBeNull();
        expect((float) $row->calculated_primary_post_id_double)->toBe((float) $primary->id * 2);
    });
});
