<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Person;
use App\Models\PersonPurchase;
use App\Services\SegmentQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Segments can pick people by what they bought, using the purchases platforms reported. */
class PurchaseSegmentTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Acme']);
    }

    protected function person(string $name, array $purchases): Person
    {
        $person = (new Person())->forceFill(['company_id' => $this->company->id, 'first_name' => $name, 'email' => strtolower($name).'@x.com']);
        $person->save();
        foreach ($purchases as $i => [$cents, $daysAgo]) {
            (new PersonPurchase())->forceFill([
                'company_id' => $this->company->id, 'person_id' => $person->id, 'platform' => 'stripe', 'external_id' => $name.$i,
                'amount' => $cents, 'currency' => 'AUD', 'purchased_at' => now()->subDays($daysAgo),
            ])->save();
        }

        return $person;
    }

    protected function names(array $rules, string $match = 'all'): array
    {
        return SegmentQuery::query($rules, $match, $this->company->id)->orderBy('first_name')->pluck('first_name')->all();
    }

    public function test_people_are_picked_by_recent_purchases_count_and_total_spent(): void
    {
        $this->person('Ann', [[5000, 3], [7000, 40]]);   // 2 purchases, $120, one this week
        $this->person('Bob', [[2000, 100]]);             // 1 purchase, $20, long ago
        $this->person('Cat', []);                        // never bought

        $this->assertSame(['Ann'], $this->names([['field' => 'purchased_recently', 'op' => 'yes', 'value' => 7]]));
        $this->assertSame(['Bob', 'Cat'], $this->names([['field' => 'purchased_recently', 'op' => 'no', 'value' => 7]]));
        $this->assertSame(['Ann'], $this->names([['field' => 'purchase_count', 'op' => 'at_least', 'value' => 2]]));
        $this->assertSame(['Bob'], $this->names([['field' => 'purchase_count', 'op' => 'equals', 'value' => 1]]));
        $this->assertSame(['Bob', 'Cat'], $this->names([['field' => 'purchase_count', 'op' => 'at_most', 'value' => 1]]));
        $this->assertSame(['Ann'], $this->names([['field' => 'total_spent', 'op' => 'at_least', 'value' => 100]])); // whole dollars
        $this->assertSame(['Bob', 'Cat'], $this->names([['field' => 'total_spent', 'op' => 'less_than', 'value' => 100]]));
        $this->assertSame(['Ann', 'Cat'], $this->names([['field' => 'total_spent', 'op' => 'at_least', 'value' => 100], ['field' => 'purchase_count', 'op' => 'equals', 'value' => 0]], 'any'));
    }

    public function test_other_companies_purchases_never_count(): void
    {
        $other = Company::create(['name' => 'Other']);
        $this->person('Ann', [[5000, 1]]);
        $this->assertSame([], SegmentQuery::query([['field' => 'purchase_count', 'op' => 'at_least', 'value' => 1]], 'all', $other->id)->pluck('first_name')->all());
    }

    public function test_the_rule_builder_is_told_about_the_new_fields(): void
    {
        $this->assertSame(['days', 'number', 'money'], [SegmentQuery::FIELDS['purchased_recently'][1], SegmentQuery::FIELDS['purchase_count'][1], SegmentQuery::FIELDS['total_spent'][1]]);
    }
}
