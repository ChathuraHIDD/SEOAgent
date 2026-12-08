<?php

namespace SEOAgentApp\Connectors;

/**
 * How the agent reads and edits a website.
 *
 * Unified fields:
 *   title             – the visible H1 / product or collection name
 *   seo_title         – the <title> shown in search results
 *   meta_description  – the search-result snippet
 *   content           – main HTML body / product description / collection intro
 *   excerpt           – product short description (WooCommerce)
 *   alt_text          – image alt text (ref_type "image")
 */
interface Connector
{
    public function platform(): string;

    /** @return array{ok:bool, message:string, capabilities:string[]} */
    public function test(): array;

    public function canWrite(): bool;

    /** @return list<array{ref_type:string, ref_id:string, url:string, title:string}> */
    public function inventory(int $limit): array;

    /** Fields the agent may propose changes for on an object type. */
    public function fields(string $refType): array;

    /** Whether a proposed change to this field can be written to the site (otherwise it is a recommendation). */
    public function writable(string $refType, string $field): bool;

    /**
     * Current state of one object:
     * ['url','title','seo_title','meta_description','content','excerpt','language',
     *  'images' => [['id','src','alt']], 'facts' => [...]]  (missing keys = unknown)
     */
    public function read(string $refType, string $refId): ?array;

    /** @return true|string true on success, otherwise an error message */
    public function write(string $refType, string $refId, string $field, string $value): bool|string;

    /** Create an unpublished draft page; returns its edit URL, or null if unsupported. */
    public function createDraft(string $title, string $html, string $seoTitle, string $metaDescription): ?string;
}
