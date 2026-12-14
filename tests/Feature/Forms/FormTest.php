<?php

namespace Tests\Feature\Forms;

use Illuminate\Support\Facades\DB;
use Tests\Feature\CompanyTestCase;

class FormTest extends CompanyTestCase
{
    private const FIELDS = [
        ['key' => 'reason', 'label' => 'Reason', 'type' => 'text', 'required' => true],
        ['key' => 'days', 'label' => 'Days', 'type' => 'number'],
        ['key' => 'on', 'label' => 'Day', 'type' => 'date'],
        ['key' => 'at', 'label' => 'Time', 'type' => 'datetime'],
        ['key' => 'kind', 'label' => 'Kind', 'type' => 'select', 'options' => ['a', 'b']],
        ['key' => 'tags', 'label' => 'Tags', 'type' => 'multi_select', 'options' => ['a', 'b']],
        ['key' => 'agreed', 'label' => 'Agreed', 'type' => 'checkbox', 'required' => true],
        ['key' => 'papers', 'label' => 'Papers', 'type' => 'file', 'file_types' => ['pdf'], 'max_files' => 1, 'max_kb' => 10],
    ];

    public function test_who_may_build_and_read(): void
    {
        $admin = $this->member('admin')['token'];
        $employee = $this->member('employee')['token'];
        $auditor = $this->member('auditor')['token'];
        $new = ['title' => 'Request', 'fields' => self::FIELDS];

        $this->as($employee, 'POST', '/forms', $new)->assertForbidden();
        $form = $this->as($admin, 'POST', '/forms', $new)->assertCreated()->json('id');
        $this->as($employee, 'GET', "/forms/{$form}")->assertOk()->assertJsonPath('fields.4.options', ['a', 'b']);
        $this->as($employee, 'PUT', "/forms/{$form}", $new)->assertForbidden();
        $this->as($employee, 'DELETE', "/forms/{$form}")->assertForbidden();
        $this->as($employee, 'GET', "/forms/{$form}/submissions")->assertForbidden();
        $this->as($auditor, 'GET', "/forms/{$form}/submissions")->assertOk();
        $this->as($admin, 'POST', '/forms', $new)->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->as($admin, 'PUT', "/forms/{$form}", [...$new, 'title' => 'Renamed'])->assertNoContent();
    }

    public function test_a_definition_is_checked(): void
    {
        $admin = $this->member('admin')['token'];
        $field = ['key' => 'a', 'label' => 'A', 'type' => 'text'];
        $bad = [
            'fields' => [],
            'fields.0.key' => [[...$field, 'key' => 'Not a key']],
            'fields.1.key' => [$field, $field],
            'fields.0.type' => [[...$field, 'type' => 'script']],
            'fields.0.options' => [[...$field, 'type' => 'select']],
        ];

        foreach ($bad as $at => $fields) {
            $this->as($admin, 'POST', '/forms', ['title' => 'T', 'fields' => $fields])->assertUnprocessable()->assertJsonValidationErrors($at);
        }
        $this->as($admin, 'POST', '/forms', ['title' => 'T', 'fields' => [[...$field, 'type' => 'select', 'options' => ['x', 'x']]]])
            ->assertJsonValidationErrors('fields.0.options');
        $this->as($admin, 'POST', '/forms', ['title' => 'T', 'entity' => 'company', 'fields' => [[...$field, 'type' => 'file']]])
            ->assertJsonValidationErrors('fields.0.type');
    }

    public function test_answers_are_checked_and_stored_in_one_shape(): void
    {
        $admin = $this->member('admin')['token'];
        $sender = $this->member('employee');
        $form = $this->as($admin, 'POST', '/forms', ['title' => 'Request', 'fields' => self::FIELDS])->json('id');
        $good = ['reason' => 'why', 'agreed' => true];
        $to = "/forms/{$form}/submissions";

        $bad = [
            'reason' => ['agreed' => true],
            'agreed' => ['reason' => 'why', 'agreed' => false],
            'days' => [...$good, 'days' => '5'],
            'on' => [...$good, 'on' => '14/12/2026'],
            'kind' => [...$good, 'kind' => 'c'],
            'tags.0' => [...$good, 'tags' => ['c']],
            'other' => [...$good, 'other' => 1],
        ];
        foreach ($bad as $key => $answers) {
            $this->as($sender['token'], 'POST', $to, ['answers' => $answers])->assertUnprocessable()->assertJsonValidationErrors("answers.{$key}");
        }

        $this->as($sender['token'], 'POST', $to, ['answers' => [...$good, 'days' => 2.5, 'at' => '2026-12-14T10:00:00+06:00']])->assertCreated();
        $this->as($admin, 'GET', $to)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.answers.at', '2026-12-14T04:00:00Z')->assertJsonPath('data.0.answers.days', 2.5)
            ->assertJsonPath('data.0.submitted_by', $sender['user']);
        $this->as($admin, 'GET', "{$to}?search=nobody&sort=created_at")->assertJsonCount(0, 'data');
        $this->as($admin, 'GET', '/forms?kind=open&search=requ&sort=-title')->assertJsonCount(1, 'data');
        $this->as($admin, 'GET', '/forms?kind=off')->assertJsonCount(0, 'data');
        // Filled in, so it stays; switched off, it takes no more.
        $this->as($admin, 'DELETE', "/forms/{$form}")->assertConflict();
        $this->as($admin, 'PUT', "/forms/{$form}", ['title' => 'Request', 'fields' => self::FIELDS, 'is_active' => false])->assertNoContent();
        $this->as($sender['token'], 'POST', $to, ['answers' => $good])->assertNotFound();
    }

    public function test_only_ones_own_file_can_be_attached_and_it_then_stays(): void
    {
        $admin = $this->member('admin');
        $sender = $this->member('employee');
        $file = fn (string $by, string $name = 'a.pdf', int $size = 100): string => (string) $this->in(fn () => DB::table('core.files')->insertGetId([
            'name' => $name, 'mime' => 'application/pdf', 'size' => $size, 'sha256' => str_repeat('0', 64), 'uploaded_by' => $by,
        ]));
        $form = $this->as($admin['token'], 'POST', '/forms', ['title' => 'Request', 'fields' => self::FIELDS])->json('id');
        $send = fn (array $papers) => $this->as($sender['token'], 'POST', "/forms/{$form}/submissions", [
            'answers' => ['reason' => 'why', 'agreed' => true, 'papers' => $papers],
        ]);

        foreach ([$file($admin['user']), $file($sender['user'], 'a.png'), $file($sender['user'], 'big.pdf', 20000)] as $refused) {
            $send([$refused])->assertUnprocessable()->assertJsonValidationErrors('answers.papers');
        }
        $mine = $file($sender['user']);
        $send([$mine, $file($sender['user'])])->assertUnprocessable();

        $submission = $send([$mine])->assertCreated()->json('id');
        $link = "/forms/{$form}/submissions/{$submission}/files/{$mine}/link";
        $this->as($admin['token'], 'GET', $link)->assertOk()->assertJsonStructure(['url', 'expires_at']);
        $this->as($sender['token'], 'GET', $link)->assertForbidden();
        $this->as($admin['token'], 'GET', "/forms/{$form}/submissions/{$submission}/files/{$file($sender['user'])}/link")->assertNotFound();
        $this->as($sender['token'], 'DELETE', "/files/{$mine}")->assertConflict();
    }

    public function test_custom_fields_on_the_company_structure(): void
    {
        $admin = $this->member('admin')['token'];
        $company = ['name' => 'Acme', 'country_code' => 'BD', 'currency_code' => 'BDT'];

        $this->as($admin, 'POST', '/companies', [...$company, 'custom_fields' => ['bin' => 'x']])->assertJsonValidationErrors('custom_fields.bin');
        $set = ['title' => 'Company extras', 'entity' => 'company', 'fields' => [['key' => 'bin', 'label' => 'BIN', 'type' => 'text', 'required' => true]]];
        $form = $this->as($admin, 'POST', '/forms', $set)->assertCreated()->json('id');
        $this->as($admin, 'POST', '/forms', [...$set, 'title' => 'Second'])->assertJsonValidationErrors('entity');

        $this->as($admin, 'POST', '/companies', $company)->assertJsonValidationErrors('custom_fields.bin');
        $id = $this->as($admin, 'POST', '/companies', [...$company, 'custom_fields' => ['bin' => '123']])->assertCreated()->json('id');
        // Left out, they stay; sent, they are checked.
        $this->as($admin, 'PUT', "/companies/{$id}", $company)->assertNoContent();
        $this->as($admin, 'GET', '/companies')->assertJsonPath('data.0.custom_fields.bin', '123');
        $this->as($admin, 'PUT', "/companies/{$id}", [...$company, 'custom_fields' => []])->assertJsonValidationErrors('custom_fields.bin');

        // Once the field is gone, sending back what was read still saves.
        $this->as($admin, 'DELETE', "/forms/{$form}")->assertNoContent();
        $this->as($admin, 'PUT', "/companies/{$id}", [...$company, 'custom_fields' => ['bin' => '123']])->assertNoContent();
        $this->as($admin, 'GET', '/companies')->assertJsonMissingPath('data.0.custom_fields.bin');
    }
}
