<?php

declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/bootstrap.php';

/**
 * Projekty pouzivaji CSP s nonce bez 'unsafe-inline'. Nonce povoli jen <script> s n:nonce (Latte ho
 * samo nedoplni), inline handlery (onclick=...) ani javascript: URL prohlizec nespusti.
 * Bez 'unsafe-inline' ve style-src prohlizec zahodi i atributy style="..." (vcetne HTML
 * vkladaneho skriptem) a <style> bez nonce.
 */

$templates = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../src')) as $file) {
	if ($file->getExtension() === 'latte') {
		$templates[$file->getFilename()] = file_get_contents($file->getPathname());
	}
}


test('sablony nemaji inline handlery udalosti', function () use ($templates) {
	Assert::notSame([], $templates);
	foreach ($templates as $name => $template) {
		Assert::notMatch('~\son[a-z]+\s*=~i', $template, $name);
	}
});


test('inline skripty maji nonce', function () use ($templates) {
	foreach ($templates as $name => $template) {
		Assert::notMatch('~<script\b(?![^>]*\bn:nonce\b)(?![^>]*\bsrc=)[^>]*>~i', $template, $name);
	}
});


test('sablony nemaji javascript: URL', function () use ($templates) {
	foreach ($templates as $name => $template) {
		Assert::notMatch('~javascript:~i', $template, $name);
	}
});


test('sablony nemaji inline styly', function () use ($templates) {
	foreach ($templates as $name => $template) {
		Assert::notMatch('~\sstyle\s*=~i', $template, $name);
		Assert::notMatch('~<style\b~i', $template, $name);
	}
});


test('vyber ulozeneho filtru nese id filtru v data atributu', function () use ($templates) {
	Assert::contains('<a data-grid-filter-id="{$gridFilter->getId()}">', $templates['DataGrid.latte']);
});


test('kliknuti na ulozeny filtr obsluhuje delegovany listener ve skriptu gridu', function () use ($templates) {
	Assert::match('~\{define gridScript\}.*document\.addEventListener\(\'click\'.*closest\(\'\[data-grid-filter-id\]\'\).*\{=\\\\ADT\\\\Datagrid\\\\Component\\\\DataGrid::SELECTED_GRID_FILTER_KEY\}.*form\.submit\(\).*\{/define\}~s', $templates['DataGrid.latte']);
});


test('skript gridu se v AJAX odpovedi nevykresluje', function () use ($templates) {
	Assert::match('~\{if !\$presenter->isAjax\(\)\}\s*\{include gridScript\}\s*\{/if\}~', $templates['DataGrid.latte']);
});
