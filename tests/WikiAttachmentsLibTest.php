<?php

/**
 * The attachment service: what is accepted, how it is stored and named, and
 * what the download answers.
 */
class WikiAttachmentsLibTest extends WikiTestCase
{
	private const PNG_BYTES = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

	private const PDF_BYTES = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";

	public function test_a_php_file_named_as_a_png_is_refused_by_its_content(): void
	{
		$page_id = $this->create_attachment_page('adjunto-php');
		$orphans = $this->stored_file_count();

		$this->fake_upload("<?php echo 'pwned'; ?>\n", 'foto.png');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessageMatches('/text\/x-php.*not one of the configured types/');

		try {
			$this->attachments->upload($page_id);
		} finally {
			$this->clear_uploads();

			$this->assertSame([], $this->attachments->list_for_page($page_id), 'a refused upload writes no row');
			$this->assertSame($orphans, $this->stored_file_count(), 'a refused upload writes no file');
		}
	}

	public function test_a_plain_text_with_a_php_tag_is_refused_even_though_text_is_allowed(): void
	{
		$page_id = $this->create_attachment_page('adjunto-texto');

		// finfo reads this one as text/plain, an accepted type, so only the content guard stops it.
		$this->fake_upload("Notas de la reunion\n<?php system('id'); ?>\n", 'notas.txt');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessageMatches('/executable markup/');

		try {
			$this->attachments->upload($page_id);
		} finally {
			$this->clear_uploads();
			$this->assertSame([], $this->attachments->list_for_page($page_id));
		}
	}

	public function test_an_svg_is_refused_because_it_runs_script(): void
	{
		$page_id = $this->create_attachment_page('adjunto-svg');

		$this->fake_upload('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'logo.svg');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessageMatches('/image\/svg\+xml/');

		try {
			$this->attachments->upload($page_id);
		} finally {
			$this->clear_uploads();
		}
	}

	public function test_the_size_limit_is_the_configured_one(): void
	{
		$page_id = $this->create_attachment_page('adjunto-tamano');
		$bytes   = self::PDF_BYTES;
		$bytes   = str_pad((string) $bytes, 4096, "\n% padding\n");

		$previous = $this->set_config_item('wiki_attachments_max_bytes', 1024);

		try {
			$this->fake_upload($bytes, 'informe.pdf');

			try {
				$this->attachments->upload($page_id);
				$this->fail('an upload over the configured limit must be refused');
			} catch (InvalidArgumentException $exception) {
				$this->assertStringContainsString('over the configured limit of 1024', $exception->getMessage());
			}

			$this->assertSame([], $this->attachments->list_for_page($page_id));
		} finally {
			$this->restore_config_item('wiki_attachments_max_bytes', $previous);
			$this->clear_uploads();
		}

		$this->assertSame(10485760, $this->attachments->max_bytes(), 'the limit is back to the configured default');
	}

	public function test_an_accepted_type_is_stored_with_the_configured_extension(): void
	{
		$page_id  = $this->create_attachment_page('adjunto-png');
		$bytes    = base64_decode(self::PNG_BYTES, true);
		$this->fake_upload((string) $bytes, 'Foto.PNG');
		$row = $this->track_attachment($this->attachments->upload($page_id));
		$this->clear_uploads();

		$this->assertSame('image/png', $row['mime_type']);
		$this->assertSame(strlen((string) $bytes), (int) $row['size_bytes']);
		$this->assertSame($page_id, (int) $row['page_id']);
		$this->assertMatchesRegularExpression('~^private/wiki/attachments/\d{4}/\d{2}/[0-9a-f]{32}\.png$~', (string) $row['storage_path']);
		$this->assertStringEndsWith('.png', (string) $row['file_name'], 'the stored extension comes from the configuration, not from the name sent');
	}

	public function test_the_path_on_disk_never_carries_the_original_name(): void
	{
		$page_id = $this->create_attachment_page('adjunto-ruta');
		$this->fake_upload(self::PDF_BYTES, 'Reporte Anual (v2).pdf');
		$row = $this->track_attachment($this->attachments->upload($page_id));
		$this->clear_uploads();

		$storage_path = (string) $row['storage_path'];
		$absolute     = $this->attachments->path($row);

		foreach (['reporte', 'anual', 'v2', 'Reporte', 'Anual'] as $fragment) {
			$this->assertStringNotContainsStringIgnoringCase($fragment, $storage_path, 'the stored path must not carry the client name');
			$this->assertStringNotContainsStringIgnoringCase($fragment, $absolute, 'the path on disk must not carry the client name');
		}

		$this->assertStringStartsWith('private/', $storage_path);
		$this->assertStringNotContainsString('..', $storage_path);
		$this->assertStringContainsString('/private/wiki/attachments/', $absolute);
		$this->assertStringNotContainsString('/public/', $absolute, 'the file is outside the web root');
	}

	public function test_a_pdf_download_carries_the_three_headers(): void
	{
		$page_id = $this->create_attachment_page('adjunto-pdf');
		$bytes   = self::PDF_BYTES;
		$this->fake_upload($bytes, 'Informe final.pdf');
		$row = $this->track_attachment($this->attachments->upload($page_id));
		$this->clear_uploads();

		$headers = $this->attachments->headers($row);

		$this->assertSame('Content-Type: application/pdf', $headers[0]);
		$this->assertSame(
			'Content-Disposition: attachment; filename="Informe final.pdf"; filename*=UTF-8\'\'Informe%20final.pdf',
			$headers[1],
		);
		$this->assertSame('X-Content-Type-Options: nosniff', $headers[2]);
		$this->assertSame('Content-Length: ' . strlen($bytes), $headers[3]);

		$this->assertSame($bytes, file_get_contents($this->attachments->path($row)), 'the stored bytes are the uploaded ones');
	}

	public function test_an_image_is_served_inline(): void
	{
		$page_id = $this->create_attachment_page('adjunto-inline');
		$this->fake_upload((string) base64_decode(self::PNG_BYTES, true), 'diagrama.png');
		$row = $this->track_attachment($this->attachments->upload($page_id));
		$this->clear_uploads();

		$headers = $this->attachments->headers($row);

		$this->assertStringStartsWith('Content-Disposition: inline; filename="diagrama.png"', $headers[1]);
		$this->assertSame('X-Content-Type-Options: nosniff', $headers[2]);
	}

	public function test_delete_marks_the_row_and_keeps_it_out_of_the_live_list(): void
	{
		$page_id = $this->create_attachment_page('adjunto-borrado');
		$this->fake_upload(self::PDF_BYTES, 'borrador.pdf');
		$row = $this->track_attachment($this->attachments->upload($page_id));
		$this->clear_uploads();

		$deleted = $this->attachments->delete((int) $row['id']);

		$this->assertSame(1, (int) $deleted['deleted']);
		$this->assertSame(0, (int) $deleted['enabled']);
		$this->assertSame('borrador.pdf', $deleted['file_name'], 'the record survives the delete');

		$this->assertNull($this->attachments->find((int) $row['id']), 'a deleted attachment is not a live row');
		$this->assertNotNull($this->attachments->find((int) $row['id'], include_deleted: true), 'the row is still there');
		$this->assertSame([], $this->attachments->list_for_page($page_id));
		$this->assertCount(1, $this->attachments->list_for_page($page_id, include_deleted: true));

		$this->assertFileExists($this->attachments->path($row), 'the bytes stay: a revision still links to them');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessageMatches('/does not exist/');
		$this->attachments->serve((int) $row['id']);
	}

	public function test_a_revision_that_links_to_a_deleted_attachment_keeps_its_reference(): void
	{
		$page_id = $this->create_attachment_page('adjunto-historia');
		$this->fake_upload(self::PDF_BYTES, 'anexo.pdf');
		$row = $this->track_attachment($this->attachments->upload($page_id));
		$this->clear_uploads();

		$url  = $this->attachments->url((int) $row['id']);
		$body = "Ver el [anexo]({$url}) del informe.\n";
		$this->pages->update($page_id, ['body_markdown' => $body], author_id: 8);

		$this->attachments->delete((int) $row['id']);

		$revisions = $this->pages->revisions($page_id);
		$this->assertSame($body, $revisions[0]['body_markdown'], 'the saved revision is untouched by the delete');
		$this->assertStringContainsString($url, $this->pages->render($page_id), 'the rendered page still carries the link');

		$tombstone = $this->attachments->find((int) $row['id'], include_deleted: true);
		$this->assertNotNull($tombstone, 'the id the revision points at still resolves to a record');
		$this->assertSame(1, (int) $tombstone['deleted']);
	}

	public function test_the_url_carries_the_row_id_and_never_the_name(): void
	{
		$page_id = $this->create_attachment_page('adjunto-url');
		$this->fake_upload(self::PDF_BYTES, 'Presupuesto 2027.pdf');
		$row = $this->track_attachment($this->attachments->upload($page_id));
		$this->clear_uploads();

		$url = $this->attachments->url((int) $row['id']);

		$this->assertSame('/wiki/attachments/' . (int) $row['id'], $url);
		$this->assertStringNotContainsStringIgnoringCase('presupuesto', $url);
		$this->assertStringNotContainsString('private/', $url, 'the storage path is not the public route');
	}

	public function test_the_download_name_is_sanitised(): void
	{
		$page_id = $this->create_attachment_page('adjunto-nombre');
		$this->fake_upload((string) base64_decode(self::PNG_BYTES, true), "../../evil.php\0.png");
		$row = $this->track_attachment($this->attachments->upload($page_id));
		$this->clear_uploads();

		$file_name = (string) $row['file_name'];

		$this->assertStringNotContainsString('/', $file_name);
		$this->assertStringNotContainsString('\\', $file_name);
		$this->assertStringNotContainsString("\0", $file_name);
		$this->assertStringStartsWith('evil', $file_name, 'the stem of the client name is kept for the user');

		$headers = $this->attachments->headers($row);
		$this->assertStringContainsString('filename="evil', $headers[1]);
		$this->assertStringNotContainsString("\0", $headers[1]);
	}

	public function test_a_name_that_would_be_saved_as_code_gets_the_stored_extension(): void
	{
		$page_id = $this->create_attachment_page('adjunto-extension');
		$this->fake_upload((string) base64_decode(self::PNG_BYTES, true), 'payload.php');
		$row = $this->track_attachment($this->attachments->upload($page_id));
		$this->clear_uploads();

		$this->assertSame('payload.png', $row['file_name']);
	}

	public function test_an_unknown_page_or_attachment_is_refused(): void
	{
		$page_id = $this->create_attachment_page('adjunto-desconocido');
		$this->fake_upload(self::PDF_BYTES, 'x.pdf');

		try {
			$this->attachments->upload(987654321);
			$this->fail('an unknown page must be refused');
		} catch (InvalidArgumentException $exception) {
			$this->assertStringContainsString('page 987654321 does not exist', $exception->getMessage());
		}

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessageMatches('/attachment 987654321 does not exist/');
		$this->attachments->delete(987654321);
	}

	public function test_an_upload_php_dropped_for_size_reports_why(): void
	{
		$page_id = $this->create_attachment_page('adjunto-error');

		$this->fake_upload(self::PDF_BYTES, 'enorme.pdf');
		$_FILES['userfile']['error'] = UPLOAD_ERR_INI_SIZE;

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessageMatches('/over the size the server accepts/');
		$this->attachments->upload($page_id);
	}

	public function test_the_defaults_come_from_the_module_configuration(): void
	{
		$configured = [
			'image/png',
			'image/jpeg',
			'image/gif',
			'image/webp',
			'application/pdf',
			'text/plain',
			'text/markdown',
			'text/csv',
		];

		$this->assertSame($configured, array_keys($this->attachments->allowed_mime_types()));
		$this->assertSame('png', $this->attachments->allowed_mime_types()['image/png']);
		$this->assertSame(10485760, $this->attachments->max_bytes());
		$this->assertSame('private/wiki/attachments', $this->attachments->storage_root());
		$this->assertArrayNotHasKey('image/svg+xml', $this->attachments->allowed_mime_types());
		$this->assertArrayNotHasKey('text/html', $this->attachments->allowed_mime_types());
	}

	public function test_a_row_whose_type_is_no_longer_configured_is_not_served(): void
	{
		$page_id = $this->create_attachment_page('adjunto-revocado');
		$this->fake_upload(self::PDF_BYTES, 'revocado.pdf');
		$row = $this->track_attachment($this->attachments->upload($page_id));
		$this->clear_uploads();

		$previous = $this->set_config_item('wiki_attachments_allowed_mime', ['image/png' => 'png']);

		try {
			$this->expectException(InvalidArgumentException::class);
			$this->expectExceptionMessageMatches("/type 'application\/pdf', which the configuration no longer allows/");
			$this->attachments->headers($row);
		} finally {
			$this->restore_config_item('wiki_attachments_allowed_mime', $previous);
		}
	}

	/** Sets a config item and hands back the previous value, for the finally clause. */
	private function set_config_item(string $key, mixed $value): mixed
	{
		$previous = $this->CI->config->item($key);
		$this->CI->config->set_item($key, $value);

		return $previous;
	}

	private function restore_config_item(string $key, mixed $previous): void
	{
		if ($previous === null) {
			$this->CI->config->set_item($key, null);

			return;
		}

		$this->CI->config->set_item($key, $previous);
	}

	private function clear_uploads(): void
	{
		$_FILES = [];
	}
}
