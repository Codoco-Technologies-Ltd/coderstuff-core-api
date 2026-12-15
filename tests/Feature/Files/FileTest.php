<?php

namespace Tests\Feature\Files;

use App\Modules\Core\Billing\Entitlements;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\CompanyTestCase;
use ZipArchive;

class FileTest extends CompanyTestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n";

    /** @var resource|null */
    private $scanner;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/files');
        File::deleteDirectory($this->root);
        config(['filesystems.disks.files' => ['driver' => 'local', 'root' => $this->root]]);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            throw new RuntimeException('No free port for the stand-in scanner.');
        }
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $this->scanner = proc_open([PHP_BINARY, base_path('tests/Fixtures/clamd.php'), (string) $port], [], $pipes) ?: null;
        config(['files.scanner.host' => '127.0.0.1', 'files.scanner.port' => $port]);

        $tries = 0;
        while (($open = @fsockopen('127.0.0.1', $port)) === false) {
            if (++$tries > 100) {
                throw new RuntimeException('The stand-in scanner did not start.');
            }
            usleep(20_000);
        }
        fclose($open);
    }

    protected function tearDown(): void
    {
        if ($this->scanner !== null) {
            proc_terminate($this->scanner);
            proc_close($this->scanner);
        }
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_a_clean_file_is_stored_under_the_company_and_downloaded_by_a_signed_link(): void
    {
        $member = $this->member();
        $id = $this->upload($member['token'], 'Offer letter.pdf', self::PDF)->assertCreated()->json('id');

        $this->assertSame(self::PDF, File::get("{$this->root}/tenants/{$this->acme}/files/{$id}"));
        $row = $this->in(fn () => DB::table('core.files')->where('id', $id)->first());
        $this->assertSame(
            ['Offer letter.pdf', 'application/pdf', strlen(self::PDF), hash('sha256', self::PDF), $member['user']],
            [$row->name, $row->mime, $row->size, $row->sha256, $row->uploaded_by],
        );
        $this->assertSame(1, $this->in(fn () => DB::table('core.audit_log')->where('action', 'file.created')->where('target', $id)->count()));

        $link = $this->as($member['token'], 'GET', "/files/{$id}/link")->assertOk()->json();
        $this->assertStringStartsWith("/v1/files/{$id}/download?", $link['url']);
        $download = $this->download($link['url'])->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Disposition', 'attachment; filename="Offer letter.pdf"');
        $this->assertSame(self::PDF, $download->streamedContent());

        // A name outside ASCII still downloads.
        $bangla = $this->upload($member['token'], 'নিয়োগ পত্র %.pdf', self::PDF)->assertCreated()->json('id');
        $url = $this->as($member['token'], 'GET', "/files/{$bangla}/link")->json('url');
        $this->assertStringContainsString("filename*=utf-8''", (string) $this->download($url)->assertOk()->headers->get('Content-Disposition'));
    }

    public function test_nothing_is_kept_when_the_scan_finds_something_or_cannot_run(): void
    {
        $token = $this->member()['token'];

        $this->upload($token, 'bad.txt', 'hello VIRUS-FOR-TEST')->assertUnprocessable()->assertJsonPath('code', 'infected');

        config(['files.scanner.port' => 1]);
        $this->upload($token, 'fine.txt', 'hello')->assertServiceUnavailable()->assertJsonPath('code', 'scan_unavailable');
        config(['files.scanner.host' => null]);
        $this->upload($token, 'fine.txt', 'hello')->assertServiceUnavailable();

        $this->assertSame(0, $this->in(fn () => DB::table('core.files')->count()));
        $this->assertSame([], File::isDirectory($this->root) ? File::allFiles($this->root) : []);
    }

    public function test_only_documents_and_pictures_up_to_the_limit_are_taken(): void
    {
        $token = $this->member()['token'];
        $page = '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>';

        foreach (['page.html' => $page, 'disguised.pdf' => $page, 'notes.html' => 'plain words', 'run.exe' => "MZ\x90\x00"] as $name => $content) {
            $this->upload($token, $name, $content)->assertJsonValidationErrorFor('file');
        }
        config(['files.max_kb' => 1]);
        $this->upload($token, 'long.txt', str_repeat('a ', 600))->assertJsonValidationErrorFor('file');
        $this->app['auth']->forgetGuards();
        $this->postJson('https://acme.example.test/v1/files')->assertUnauthorized();
    }

    public function test_the_plan_limit_on_storage_is_kept_and_an_add_on_raises_it(): void
    {
        $token = $this->member()['token'];
        $entitlements = app(Entitlements::class);
        $plan = (string) DB::table('plans')->insertGetId(['code' => 'tiny', 'name' => 'tiny']);
        DB::table('plan_entitlements')->insert(['plan_id' => $plan, 'key' => 'storage_mb', 'kind' => 'limit', 'value' => 1]);
        $entitlements->assignPlan($this->acme, $plan);
        $big = str_repeat('a ', 300_000);

        $this->upload($token, 'one.txt', $big)->assertCreated();
        $this->upload($token, 'two.txt', $big)->assertForbidden()->assertJsonPath('code', 'limit_reached');
        $this->assertSame(1, $this->in(fn () => DB::table('core.audit_log')->where('action', 'file.refused')->count()));
        $this->assertSame(1, $this->in(fn () => DB::table('core.files')->count()));
        $this->assertCount(1, File::allFiles("{$this->root}/tenants/{$this->acme}/files"));

        $addOn = (string) DB::table('add_ons')->insertGetId(['code' => 'space', 'name' => 'space', 'key' => 'storage_mb', 'kind' => 'limit', 'amount' => 5]);
        $entitlements->setAddOn($this->acme, $addOn, 1);
        $this->upload($token, 'two.txt', $big)->assertCreated();
    }

    public function test_word_and_excel_files_are_known_however_their_parts_are_ordered(): void
    {
        $token = $this->member()['token'];
        // As LibreOffice writes them: the list of parts is not first, so the content reads as a plain zip.
        $zip = function (array $parts): string {
            $path = (string) tempnam(sys_get_temp_dir(), 'zip');
            $archive = new ZipArchive;
            $archive->open($path, ZipArchive::OVERWRITE);
            foreach ($parts as $part) {
                $archive->addFromString($part, '<r>'.bin2hex(random_bytes(1500)).'</r>');
            }
            $archive->close();

            return File::get($path);
        };

        $this->upload($token, 'letter.docx', $zip(['docProps/app.xml', 'word/document.xml', '[Content_Types].xml']))
            ->assertCreated()->assertJsonPath('mime', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $this->upload($token, 'sheet.xlsx', $zip(['docProps/app.xml', 'xl/workbook.xml', '[Content_Types].xml']))
            ->assertCreated()->assertJsonPath('mime', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->upload($token, 'archive.docx', $zip(['a.txt', 'b.txt']))->assertJsonValidationErrorFor('file');
        $this->upload($token, 'sheet.docx', $zip(['docProps/app.xml', 'xl/workbook.xml', '[Content_Types].xml']))->assertJsonValidationErrorFor('file');
    }

    public function test_a_link_is_for_one_file_of_one_company_for_a_few_minutes(): void
    {
        $member = $this->member();
        $id = $this->upload($member['token'], 'a.txt', 'mine')->json('id');
        $url = $this->as($member['token'], 'GET', "/files/{$id}/link")->json('url');
        $this->company('beta');

        $this->download($url)->assertOk();
        $this->download($url, 'beta')->assertNotFound();
        $this->download("{$url}0")->assertForbidden();
        $this->download(explode('?', $url)[0])->assertForbidden();
        $this->travel(6)->minutes();
        $this->download($url)->assertForbidden();
    }

    public function test_only_the_one_who_uploaded_a_file_reaches_it_here(): void
    {
        $member = $this->member();
        $id = $this->upload($member['token'], 'a.txt', 'mine')->json('id');
        $url = $this->as($member['token'], 'GET', "/files/{$id}/link")->json('url');

        foreach ([$this->member()['token'], $this->member('admin')['token']] as $other) {
            $this->as($other, 'GET', "/files/{$id}/link")->assertNotFound();
            $this->as($other, 'DELETE', "/files/{$id}")->assertNotFound();
        }

        $this->as($member['token'], 'DELETE', "/files/{$id}")->assertNoContent();
        $this->assertFileDoesNotExist("{$this->root}/tenants/{$this->acme}/files/{$id}");
        $this->as($member['token'], 'GET', "/files/{$id}/link")->assertNotFound();
        $this->download($url)->assertNotFound();
        $this->assertSame(1, $this->in(fn () => DB::table('core.audit_log')->where('action', 'file.deleted')->count()));
    }

    /**
     * A real file on disk, so that its type is read from what is in it.
     *
     * @return TestResponse<Response>
     */
    private function upload(string $token, string $name, string $content): TestResponse
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'up');
        File::put($path, $content);

        return $this->as($token, 'POST', '/files', ['file' => new UploadedFile($path, $name, null, null, true)]);
    }

    /** @return TestResponse<Response> */
    private function download(string $url, string $company = 'acme'): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->get("https://{$company}.example.test{$url}");
    }
}
