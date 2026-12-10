<?php

declare(strict_types=1);

namespace Tests\Feature\OrderSummary;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Merchandise\Models\Buyer;
use App\Modules\OrderSummary\Models\OsChange;
use App\Modules\OrderSummary\Models\OsOrder;
use App\Modules\OrderSummary\Support\ColumnCatalog;
use App\Modules\OrderSummary\Support\OrderDocuments;
use App\Modules\Tenancy\Models\Company;
use App\Shared\Files\Models\FileAttachment;
use App\Shared\Scopes\TenantScope;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Order Summary's Document column (user, 2026-12-04): files under the names
 * of the list, uploaded before a new order is saved (and droppable until
 * then), added to a saved order at once, never changed by the sheet's saves,
 * removed after saving by an admin alone; another company never reaches them.
 */
class OrderDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $owner;

    private User $merch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::actingAsTenant($this->delta);
        $this->owner = TenantFixture::user($this->delta, 'COMPANY_OWNER', 'owner@delta.test');
        ColumnCatalog::ensure($this->delta->id);
        \App\Modules\OrderSummary\Models\OsColumn::query()->update(['required' => false]);
        Role::query()->whereNull('company_id')->where('name', 'VIEWER')->firstOrFail()->givePermissionTo(['ordersummary.view', 'ordersummary.view_all', 'ordersummary.create', 'ordersummary.update']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->merch = TenantFixture::user($this->delta, 'VIEWER', 'karim@delta.test');
        Buyer::query()->create(['company_id' => $this->delta->id, 'code' => 'HM', 'name' => 'H&M Hennes & Mauritz', 'short_name' => 'H&M', 'pi_address' => 'EU', 'registered_from' => '2026-01-01', 'active' => true]);
    }

    public function test_files_go_with_a_new_order_and_after_saving_only_an_admin_removes_one(): void
    {
        // The column sits right after Remarks; its names come from the list.
        $meta = $this->api($this->merch)->getJson('/api/v1/order-summary/meta')->assertOk()->json('data');
        $keys = array_column($meta['columns'], 'key');
        $this->assertSame(array_search('remarks', $keys, true) + 1, array_search('documents', $keys, true));
        $this->assertSame(OrderDocuments::KINDS, $meta['documents']['kinds']);
        $this->assertSame(250, $meta['documents']['max_mb']);
        $this->assertFalse($meta['can']['document_delete']);

        // Before saving: uploaded, and the uploader may drop one again (the file goes with it).
        $tech = $this->upload($this->merch, 'Tech Pack', 'techpack.pdf');
        $spec = $this->upload($this->merch, 'Measurement Spec', 'spec.pdf');
        $dropped = $this->upload($this->merch, 'Other 1', 'wrong.pdf');
        $this->api($this->owner)->deleteJson("/api/v1/order-summary/documents/{$dropped['file_id']}")->assertNoContent(); // an admin may too
        $this->assertNull(FileAttachment::query()->find($dropped['file_id']));
        $other = $this->upload($this->owner, 'Other 2', 'owner.pdf');
        $this->api($this->merch)->deleteJson("/api/v1/order-summary/documents/{$other['file_id']}")->assertForbidden(); // someone else's upload

        // A name off the list, or a file type not taken, is refused.
        $this->api($this->merch)->post('/api/v1/order-summary/documents', ['kind' => 'Not a name', 'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->api($this->merch)->post('/api/v1/order-summary/documents', ['kind' => 'Other 3', 'file' => UploadedFile::fake()->createWithContent('notes.txt', 'plain text')], ['Accept' => 'application/json'])->assertStatus(415);

        // Saved with the new order: the server writes each entry out itself.
        $row = $this->api($this->merch)->postJson('/api/v1/order-summary/orders', ['rows' => [['values' => [
            'buyer' => 'H&M', 'style_number_name' => ['2241405 Solid'],
            'documents' => [['kind' => 'Tech Pack', 'file_id' => $tech['file_id']], ['kind' => 'Measurement Spec', 'file_id' => $spec['file_id']]],
        ]]]])->assertCreated()->json('data.rows.0');
        $this->assertSame(['techpack.pdf', 'spec.pdf'], array_column($row['values']['documents'], 'name'));
        $this->assertSame($this->merch->name, $row['values']['documents'][0]['by_name']);

        // Saved: no longer droppable by its uploader, and a merchandiser's Save cannot take one off.
        $this->api($this->merch)->deleteJson("/api/v1/order-summary/documents/{$tech['file_id']}")->assertForbidden();
        $this->api($this->merch)->patchJson('/api/v1/order-summary/orders', ['rows' => [['id' => $row['id'], 'version' => $row['version'], 'values' => ['documents' => [$row['values']['documents'][0]], 'remarks' => 'Seen']]]])
            ->assertUnprocessable()->assertJsonValidationErrors('rows.0.values.documents');
        $this->assertCount(2, OsOrder::query()->find($row['id'])->values['documents']);

        // A file added on the row in Bulk Edit goes with the row's Save, logged in that save's batch with its other cells.
        $later = $this->upload($this->merch, 'Fit Sample Comments (Email)', 'fit-comments.pdf');
        $row = $this->api($this->merch)->patchJson('/api/v1/order-summary/orders', ['rows' => [['id' => $row['id'], 'version' => $row['version'], 'values' => [
            'documents' => [...$row['values']['documents'], $later], 'remarks' => 'Seen',
        ]]]])->assertOk()->json('data.rows.0');
        $this->assertSame(['techpack.pdf', 'spec.pdf', 'fit-comments.pdf'], array_column($row['values']['documents'], 'name'));
        $this->assertSame('Seen', $row['values']['remarks']);
        $batch = OsChange::query()->where('order_id', $row['id'])->where('column_key', 'remarks')->value('batch');
        $this->assertSame('Fit Sample Comments (Email): fit-comments.pdf', OsChange::query()->where('batch', $batch)->where('column_key', 'documents')->value('new_value'));
        // An admin's Save may take one off (logged as what went), and the file goes with it.
        $row = $this->api($this->owner)->patchJson('/api/v1/order-summary/orders', ['rows' => [['id' => $row['id'], 'version' => $row['version'], 'values' => [
            'documents' => array_values(array_filter($row['values']['documents'], fn ($e) => $e['file_id'] !== $later['file_id'])),
        ]]]])->assertOk()->json('data.rows.0');
        $this->assertCount(2, $row['values']['documents']);
        $this->assertNull(FileAttachment::query()->find($later['file_id']));
        $this->assertTrue(OsChange::query()->where('order_id', $row['id'])->where('column_key', 'documents')->where('old_value', 'Fit Sample Comments (Email): fit-comments.pdf')->exists());
        // Bulk Update never touches the files.
        $this->api($this->owner)->postJson('/api/v1/order-summary/orders/bulk-update', ['ids' => [$row['id']], 'values' => ['documents' => null, 'remarks' => 'Bulk']])->assertOk();
        $this->assertCount(2, OsOrder::query()->find($row['id'])->values['documents']);
        // Nor does a copy or a re-order carry the files.
        $copy = $this->api($this->merch)->postJson('/api/v1/order-summary/orders/copy', ['ids' => [$row['id']]])->assertCreated()->json('data.rows.0');
        $this->assertArrayNotHasKey('documents', array_filter($copy['values']));
        // A file another order names is not taken by a new one either.
        $stolen = $this->api($this->merch)->postJson('/api/v1/order-summary/orders', ['rows' => [['values' => ['buyer' => 'H&M', 'documents' => [['kind' => 'Tech Pack', 'file_id' => $tech['file_id']]]]]]])->assertCreated()->json('data.rows.0');
        $this->assertArrayNotHasKey('documents', array_filter($stolen['values']));

        // A saved order takes a further file at once (Tech Pack Revised 1 came later), logged.
        $added = $this->api($this->merch)->post('/api/v1/order-summary/documents', ['kind' => 'Tech Pack Revised 1', 'order_id' => $row['id'], 'file' => UploadedFile::fake()->create('techpack-r1.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated()->json('data');
        $this->assertCount(3, $added['row']['values']['documents']);
        $this->assertTrue(OsChange::query()->where('order_id', $row['id'])->where('column_key', 'documents')->where('new_value', 'Tech Pack Revised 1: techpack-r1.pdf')->exists());

        // Opened by anyone who sees the order — straight back, no redirect.
        $this->api($this->merch)->get("/api/v1/files/{$tech['file_id']}/view")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Removing a saved order's file: the merchandiser may not, the admin may — the file goes too.
        $this->api($this->merch)->deleteJson("/api/v1/order-summary/orders/{$row['id']}/documents/{$spec['file_id']}")->assertForbidden();
        $this->api($this->merch)->deleteJson("/api/v1/files/{$spec['file_id']}")->assertForbidden();
        $left = $this->api($this->owner)->deleteJson("/api/v1/order-summary/orders/{$row['id']}/documents/{$spec['file_id']}")->assertOk()->json('data.row.values.documents');
        $this->assertSame(['techpack.pdf', 'techpack-r1.pdf'], array_column($left, 'name'));
        $this->assertNull(FileAttachment::query()->find($spec['file_id']));
        $this->assertTrue(OsChange::query()->where('order_id', $row['id'])->where('column_key', 'documents')->where('old_value', 'Measurement Spec: spec.pdf')->exists());

        // Another company cannot reach the file.
        $omega = TenantFixture::company('Omega Textiles Ltd', 'OTL');
        TenantFixture::factory($omega, 'Narayanganj Unit', 'NGJ');
        $intruder = TenantFixture::user($omega, 'COMPANY_OWNER', 'owner@omega.test');
        $this->flushHeaders();
        $this->withToken(app(IssueApiToken::class)->forUser($intruder, $omega->id, 'Test')['plain'])->get("/api/v1/files/{$tech['file_id']}/view")->assertNotFound();
    }

    public function test_files_no_order_took_are_pruned_after_a_day(): void
    {
        $kept = $this->upload($this->merch, 'Tech Pack', 'kept.pdf');
        $lost = $this->upload($this->merch, 'Costing', 'lost.pdf');
        $fresh = $this->upload($this->merch, 'Other 1', 'fresh.pdf');
        $this->api($this->merch)->postJson('/api/v1/order-summary/orders', ['rows' => [['values' => ['buyer' => 'H&M', 'documents' => [['kind' => 'Tech Pack', 'file_id' => $kept['file_id']]]]]]])->assertCreated();
        FileAttachment::withoutGlobalScope(TenantScope::class)->whereKey([$kept['file_id'], $lost['file_id']])->update(['created_at' => now()->subDays(2)]);

        $this->artisan('ordersummary:prune-documents')->assertSuccessful();

        $this->assertNotNull(FileAttachment::withoutGlobalScope(TenantScope::class)->find($kept['file_id']));
        $this->assertNull(FileAttachment::withoutGlobalScope(TenantScope::class)->find($lost['file_id']));
        $this->assertNotNull(FileAttachment::withoutGlobalScope(TenantScope::class)->find($fresh['file_id'])); // still within its day
    }

    /** @return array<string, mixed> the entry the upload answers with */
    private function upload(User $user, string $kind, string $name): array
    {
        return $this->api($user)->post('/api/v1/order-summary/documents', ['kind' => $kind, 'file' => UploadedFile::fake()->create($name, 30, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.entry');
    }

    private function api(User $user): static
    {
        $this->flushHeaders();
        ['plain' => $plain] = app(IssueApiToken::class)->forUser($user, $this->delta->id, 'Test token');

        return $this->withToken($plain);
    }
}
