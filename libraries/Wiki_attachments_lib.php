<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Attachment service of the wiki module.
 *
 * The accepted types, the size limit, the storage root and the URL prefix come
 * from the module configuration. A stored file is written under a generated
 * name, so neither the path on disk nor the public URL carries the name the
 * client sent, and a refused upload is an exception the caller answers with a
 * message, never a fatal error.
 */
class Wiki_attachments_lib
{
	/** Detected types served inline; every other accepted type downloads. */
	public const INLINE_MIME_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

	/** Extensions never used to store a file nor to name a download, whatever the configuration says. */
	public const CODE_EXTENSIONS = [
		'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phtml', 'phps', 'phar',
		'html', 'htm', 'xhtml', 'shtml', 'svg', 'svgz', 'xml', 'xsl', 'js',
	];

	/** Markup that turns a stored text file into code if anything ever renders it. */
	protected const EXECUTABLE_PATTERN = '/(?:<\?php|<\?=|<script\b|<%|<!ENTITY)/i';

	/** Longer names are cut; the column holds 255 bytes. */
	protected const MAX_FILE_NAME_LENGTH = 200;

	/** @var CI_Controller */
	protected $CI;

	protected Wiki_page_attachment $attachment_model;
	protected Wiki_page $page_model;
	protected MGR_Upload_lib $upload_lib;

	public function __construct()
	{
		$this->CI = &get_instance();

		$this->CI->load->model('wiki/wiki_page');
		$this->CI->load->model('wiki/wiki_page_attachment');
		$this->CI->load->library('upload_lib');

		$this->page_model       = $this->CI->wiki_page;
		$this->attachment_model = $this->CI->wiki_page_attachment;
		$this->upload_lib       = $this->CI->upload_lib;
	}

	/**
	 * Stores the uploaded file of the current request for a page.
	 *
	 * The type is read from the bytes, never from the name or the client's
	 * declared type, and the stored extension is the configured one.
	 *
	 * @param string $field_name Name of the upload field in `$_FILES`
	 * @return array the stored row
	 * @throws InvalidArgumentException when the page is unknown or the file is not acceptable
	 * @throws RuntimeException when the file could not be stored
	 */
	public function upload(int $page_id, string $field_name = 'userfile'): array
	{
		$this->require_page($page_id);

		$original_name = '';
		$tmp_path      = mgr_get_temp_upload_path(field_name: $field_name, file_name: $original_name);
		if ($tmp_path === '' || !is_file($tmp_path)) {
			throw new InvalidArgumentException($this->missing_file_message($field_name));
		}

		$size_bytes = (int) filesize($tmp_path);
		if ($size_bytes < 1) {
			throw new InvalidArgumentException('Wiki_attachments_lib: the uploaded file is empty.');
		}

		$max_bytes = $this->max_bytes();
		if ($size_bytes > $max_bytes) {
			throw new InvalidArgumentException(
				"Wiki_attachments_lib: the file is {$size_bytes} bytes, over the configured limit of {$max_bytes}.",
			);
		}

		$mime_type = (string) mgr_detect_mime_from_file($tmp_path);
		$allowed   = $this->allowed_mime_types();
		if (!isset($allowed[$mime_type])) {
			throw new InvalidArgumentException(
				"Wiki_attachments_lib: the file content is '{$mime_type}', which is not one of the configured types: "
				. implode(', ', array_keys($allowed)) . '.',
			);
		}

		$body = file_get_contents($tmp_path);
		if ($body === false) {
			throw new RuntimeException('Wiki_attachments_lib: the uploaded file could not be read.');
		}

		// A plain-text upload is an allowed type and still may carry a PHP tag or a script block.
		if (str_starts_with($mime_type, 'text/') && preg_match(self::EXECUTABLE_PATTERN, $body) === 1) {
			throw new InvalidArgumentException(
				"Wiki_attachments_lib: the file is text with executable markup, refused even as '{$mime_type}'.",
			);
		}

		$extension   = $allowed[$mime_type];
		$directory   = $this->storage_root() . '/' . gmdate('Y/m') . '/';
		$stored_name = mgr_generate_hash(32) . '.' . $extension;

		$error  = null;
		$stored = $this->upload_lib->put_file($directory, $stored_name, $body, $error);
		if ($stored === null) {
			throw new RuntimeException('Wiki_attachments_lib: the file could not be stored: ' . ($error ?? 'unknown reason'));
		}

		$storage_path = $directory . (string) $stored['file_name'];

		$inserted = $this->attachment_model->insert([
			'page_id'      => $page_id,
			'file_name'    => $this->sanitise_file_name($original_name, $extension),
			'mime_type'    => $mime_type,
			'size_bytes'   => $size_bytes,
			'storage_path' => $storage_path,
			'create_date'  => mgr_get_now_date_time_sql_format(),
		]);

		if ($inserted === false) {
			$this->upload_lib->delete_file($storage_path);
			throw new RuntimeException('Wiki_attachments_lib: the attachment row could not be written.');
		}

		return $this->require_attachment((int) $inserted);
	}

	/**
	 * One attachment row, or null.
	 *
	 * @param bool $include_deleted Also return a row whose file was removed
	 * @return ?array the row
	 */
	public function find(int $attachment_id, bool $include_deleted = false): ?array
	{
		$row = $this->attachment_model->get($attachment_id);
		if (is_array($row)) {
			return $row;
		}

		return $include_deleted ? $this->attachment_model->get_deleted($attachment_id) : null;
	}

	/**
	 * @param bool $include_deleted Also list the removed files of the page
	 * @return array the page's attachments, oldest first
	 * @throws RuntimeException when the query failed
	 */
	public function list_for_page(int $page_id, bool $include_deleted = false): array
	{
		$rows = $include_deleted
			? $this->attachment_model->list_for_page_with_deleted($page_id)
			: $this->attachment_model->list_for_page($page_id);

		if ($rows === null) {
			throw new RuntimeException('Wiki_attachments_lib: the attachments could not be read.');
		}

		return $rows;
	}

	/**
	 * Marks an attachment deleted and keeps its row and its file.
	 *
	 * A revision that links to the file still resolves: the record is the
	 * history's, and purging bytes belongs to a retention job.
	 *
	 * @return array the stored row, with `deleted` set
	 * @throws InvalidArgumentException when there is no such live attachment
	 * @throws RuntimeException when the row could not be marked
	 */
	public function delete(int $attachment_id): array
	{
		$this->require_attachment($attachment_id);

		if (!$this->attachment_model->delete($attachment_id)) {
			throw new RuntimeException("Wiki_attachments_lib: attachment {$attachment_id} could not be marked deleted.");
		}

		$tombstone = $this->attachment_model->get_deleted($attachment_id);
		if ($tombstone === null) {
			throw new RuntimeException("Wiki_attachments_lib: attachment {$attachment_id} could not be read back after the delete.");
		}

		return $tombstone;
	}

	/**
	 * Response headers of one attachment, ready for `header()`.
	 *
	 * @return array<int,string> the headers, in the order they should be sent
	 * @throws InvalidArgumentException when the row's type is not configured any more
	 */
	public function headers(array $attachment): array
	{
		$attachment_id = (int) ($attachment['id'] ?? 0);
		$mime_type     = strtolower((string) ($attachment['mime_type'] ?? ''));

		if (!isset($this->allowed_mime_types()[$mime_type])) {
			throw new InvalidArgumentException(
				"Wiki_attachments_lib: attachment {$attachment_id} has type '{$mime_type}', which the configuration no longer allows.",
			);
		}

		$disposition = in_array($mime_type, self::INLINE_MIME_TYPES, true) ? 'inline' : 'attachment';
		$file_name   = (string) ($attachment['file_name'] ?? '');

		return [
			'Content-Type: ' . $mime_type,
			'Content-Disposition: ' . $this->content_disposition($disposition, $file_name),
			'X-Content-Type-Options: nosniff',
			'Content-Length: ' . (int) ($attachment['size_bytes'] ?? 0),
		];
	}

	/**
	 * Sends an attachment: its headers, then its bytes.
	 *
	 * @throws InvalidArgumentException when there is no such live attachment
	 * @throws RuntimeException when the stored file is gone
	 */
	public function serve(int $attachment_id): void
	{
		$attachment = $this->require_attachment($attachment_id);
		$path       = $this->path($attachment);

		foreach ($this->headers($attachment) as $header) {
			header($header);
		}

		readfile($path);
	}

	/**
	 * Absolute path of a row's stored file.
	 *
	 * @throws InvalidArgumentException when the row points outside the configured root
	 * @throws RuntimeException when the file is gone
	 */
	public function path(array $attachment): string
	{
		$attachment_id = (int) ($attachment['id'] ?? 0);
		$storage_path  = (string) ($attachment['storage_path'] ?? '');

		if (!mgr_is_allowed_file_path($storage_path) || !str_starts_with($storage_path, $this->storage_root() . '/')) {
			throw new InvalidArgumentException("Wiki_attachments_lib: attachment {$attachment_id} points outside the configured storage root.");
		}

		$path = mgr_file_path($storage_path);
		if (!is_file($path) || !is_readable($path)) {
			throw new RuntimeException("Wiki_attachments_lib: the stored file of attachment {$attachment_id} is missing or unreadable.");
		}

		return $path;
	}

	/** Public path of an attachment: the row id, never the name the client sent. */
	public function url(int $attachment_id): string
	{
		$prefix = $this->config_value('wiki_attachments_url_prefix');
		$prefix = is_string($prefix) && trim($prefix) !== '' ? '/' . trim($prefix, '/') : '/wiki/attachments';

		return $prefix . '/' . $attachment_id;
	}

	/**
	 * @return array<string,string> detected MIME type => extension it is stored with
	 * @throws RuntimeException when the configuration is missing or lists a code extension
	 */
	public function allowed_mime_types(): array
	{
		$map = $this->config_value('wiki_attachments_allowed_mime');
		if (!is_array($map) || $map === []) {
			throw new RuntimeException('Wiki_attachments_lib: wiki_attachments_allowed_mime must list at least one type.');
		}

		$allowed = [];
		foreach ($map as $mime_type => $extension) {
			if (!is_string($mime_type) || !is_string($extension) || $mime_type === '' || $extension === '') {
				throw new RuntimeException('Wiki_attachments_lib: every wiki_attachments_allowed_mime entry needs a type and an extension.');
			}

			if (in_array(strtolower($extension), self::CODE_EXTENSIONS, true)) {
				throw new RuntimeException("Wiki_attachments_lib: the configured extension '{$extension}' is code or markup and is never stored.");
			}

			$allowed[strtolower($mime_type)] = strtolower($extension);
		}

		return $allowed;
	}

	/**
	 * @return int bytes a single upload may have
	 * @throws RuntimeException when the configured limit is not a positive integer
	 */
	public function max_bytes(): int
	{
		$max_bytes = $this->config_value('wiki_attachments_max_bytes');
		if (is_string($max_bytes) && ctype_digit($max_bytes)) {
			$max_bytes = (int) $max_bytes;
		}

		if (!is_int($max_bytes) || $max_bytes < 1) {
			throw new RuntimeException('Wiki_attachments_lib: wiki_attachments_max_bytes must be a positive integer.');
		}

		return $max_bytes;
	}

	/**
	 * @return string storage URI of the upload directory, without a trailing slash
	 * @throws RuntimeException when the configured root is not under `private/`
	 */
	public function storage_root(): string
	{
		$root = $this->config_value('wiki_attachments_storage_path');
		$root = is_string($root) ? trim($root, '/') : '';

		if (!str_starts_with($root, 'private/') || str_contains($root, '..') || str_contains($root, '//')) {
			throw new RuntimeException(
				"Wiki_attachments_lib: wiki_attachments_storage_path must be a 'private/' storage URI, got '{$root}'.",
			);
		}

		return $root;
	}

	/** Why the request carried no usable file, in the terms PHP reports it. */
	protected function missing_file_message(string $field_name): string
	{
		$error = (int) ($_FILES[$field_name]['error'] ?? UPLOAD_ERR_NO_FILE);

		return match ($error) {
			UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Wiki_attachments_lib: the upload is over the size the server accepts and never arrived.',
			UPLOAD_ERR_PARTIAL => 'Wiki_attachments_lib: the upload arrived incomplete.',
			UPLOAD_ERR_NO_FILE => 'Wiki_attachments_lib: no file arrived in the request.',
			default => "Wiki_attachments_lib: the upload failed with error code {$error}.",
		};
	}

	/** @throws RuntimeException when the page does not exist */
	protected function require_page(int $page_id): array
	{
		$page = $this->page_model->get($page_id);
		if ($page === null) {
			throw new InvalidArgumentException("Wiki_attachments_lib: page {$page_id} does not exist.");
		}

		return $page;
	}

	/** @throws InvalidArgumentException when there is no such live attachment */
	protected function require_attachment(int $attachment_id): array
	{
		$row = $this->find($attachment_id);
		if ($row === null) {
			throw new InvalidArgumentException("Wiki_attachments_lib: attachment {$attachment_id} does not exist.");
		}

		return $row;
	}

	/**
	 * The download name: the client's name without path, control bytes or a
	 * code extension.
	 */
	protected function sanitise_file_name(string $original_name, string $stored_extension): string
	{
		$file_name = basename(str_replace('\\', '/', $original_name));
		$file_name = preg_replace('/[\x00-\x1f\x7f]+/u', '', $file_name) ?? '';
		$file_name = preg_replace('~[/\\\\:*?"<>|]+~u', '_', $file_name) ?? '';
		$file_name = preg_replace('/\s+/u', ' ', $file_name) ?? '';
		$file_name = trim(ltrim($file_name, '.'), ' ');
		$file_name = mb_substr($file_name, 0, self::MAX_FILE_NAME_LENGTH);

		if ($file_name === '') {
			return 'attachment.' . $stored_extension;
		}

		$client_extension = strtolower((string) pathinfo($file_name, PATHINFO_EXTENSION));
		$stem             = (string) pathinfo($file_name, PATHINFO_FILENAME);

		if (in_array($client_extension, self::CODE_EXTENSIONS, true)) {
			return ($stem === '' ? 'attachment' : $stem) . '.' . $stored_extension;
		}

		// The same extension in another case is stored lowercase, like the file.
		if ($client_extension === $stored_extension && $stem !== '') {
			return $stem . '.' . $stored_extension;
		}

		return $file_name;
	}

	/** `filename=` carries an ASCII fallback, `filename*` the real name; quotes and `%` never reach the header raw. */
	protected function content_disposition(string $disposition, string $file_name): string
	{
		$file_name  = $file_name === '' ? 'attachment' : $file_name;
		$ascii_name = preg_replace('/[^\x20-\x7e]|["\\\\%]/', '_', $file_name) ?? 'attachment';

		return "{$disposition}; filename=\"{$ascii_name}\"; filename*=UTF-8''" . rawurlencode($file_name);
	}

	/** A configuration value, read from the module's own file when nothing set it at boot. */
	protected function config_value(string $key): mixed
	{
		$value = $this->CI->config->item($key);
		if (mgr_provided($value)) {
			return $value;
		}

		$config = $this->CI->config->read('attachments', 'wiki');

		return is_array($config) ? ($config[$key] ?? null) : null;
	}
}
