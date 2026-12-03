<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Fs;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Exception\CommonMarkException;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\NodeWalker;
use League\CommonMark\Parser\MarkdownParser;
use OC;
use OCA\Collectives\Db\Collective;

class MarkdownHelper {
	/**
	 * Recursively collect text from a CommonMark node and its descendants
	 */
	private static function collectText(Node $node): string {
		if ($node instanceof Text) {
			return $node->getLiteral();
		}

		$out = '';
		foreach ($node->children() as $child) {
			$out .= self::collectText($child);
		}

		return $out;
	}
	
	private static function getDocumentWalker(string $content): NodeWalker {
		$environment = new Environment();
		$environment->addExtension(new CommonMarkCoreExtension());
		$parser = new MarkdownParser($environment);
		$document = $parser->parse($content);
		return $document->walker();
	}

	/**
	 * Extracts Markdown links and returns them with link text, href and title
	 *
	 * @throws CommonMarkException
	 */
	public static function getLinksFromContent(string $content): array {
		$walker = self::getDocumentWalker($content);

		$links = [];
		while ($event = $walker->next()) {
			if (! $event->isEntering()) {
				continue;
			}
			$node = $event->getNode();
			if (!($node instanceof Link)) {
				continue;
			}

			$textParts = [];
			foreach ($node->children() as $child) {
				$textParts[] = self::collectText($child);
			}
			$text = trim(implode('', array_filter($textParts)));

			$links[] = [
				'text' => $text,
				'href' => $node->getUrl(),
				'title' => $node->getTitle() ?? '',
			];
		}

		return $links;
	}

	/**
	 * Extracts Markdown images and returns them with alt text, url and title
	 *
	 * @throws CommonMarkException
	 */
	public static function getImageLinksFromContent(string $content): array {
		$walker = self::getDocumentWalker($content);

		$images = [];
		while ($event = $walker->next()) {
			if (! $event->isEntering()) {
				continue;
			}
			$node = $event->getNode();
			if (!($node instanceof Image)) {
				continue;
			}

			$altTextParts = [];
			foreach ($node->children() as $child) {
				$altTextParts[] = self::collectText($child);
			}
			$altText = trim(implode('', array_filter($altTextParts)));

			$images[] = [
				'alt' => $altText,
				'url' => $node->getUrl(),
				'title' => $node->getTitle() ?? '',
			];
		}

		return $images;
	}

	/**
	 * Returns hrefs that point to given collective or are relative links (.e.g. `../Page-21`)
	 */
	private static function getHrefsToCollectiveFromLinks(array $links, Collective $collective, array $trustedDomains): array {
		// Absolute URL regex
		$protocol = '^https?:\/\/';
		$trustedDomainsArray = array_map(static fn (string $domain) => str_replace('\*', '\w*', preg_quote($domain, '/')), $trustedDomains);
		$trustedDomainsPart = $trustedDomainsArray !== [] ? '(?:' . implode('|', $trustedDomainsArray) . ')' : 'localhost';
		$absoluteUrlRegex = '/' . $protocol . $trustedDomainsPart . '(?::[0-9]+)?(.+)$/';

		// Root-relative URL regex
		$ocWebrootPath = OC::$WEBROOT ? '\/+' . preg_quote(str_replace('/', '/+', trim(OC::$WEBROOT, '/')), '/') : '';
		$basePath = $ocWebrootPath . '(?:\/+index\.php)?';
		$appPath = '\/+apps\/+collectives\/+';
		$collectivePath = '(?:' . implode('|', [
			// slug may only contain ascii characters
			'[\x00-\x7F]+\-' . $collective->getId(),
			rawurlencode($collective->getName()),
		]) . ')(?=\/+)';
		$rootRelativeUrlRegex = '/^' . $basePath . $appPath . $collectivePath . '(.+)$/';

		$hrefs = [];
		foreach ($links as $link) {
			$href = $link['href'];
			if (!$href) {
				continue;
			}

			// Absolute URL (with protocol)
			if (preg_match('/^[a-zA-Z]+:\/\//', $href)) {
				// absolute link
				if (!preg_match($absoluteUrlRegex, $href, $matches)) {
					// Absolute link doesn't point to Nextcloud instance
					continue;
				}
				$href = $matches[1];
			}

			// Root-relative URL
			if (str_starts_with($href, '/')) {
				if (preg_match($rootRelativeUrlRegex, $href, $matches)) {
					$href = $matches[1];
				} else {
					// Root-relative URL doesn't point to the collective
					continue;
				}
			}

			$hrefs[] = $href;
		}

		return $hrefs;
	}

	/**
	 * Extracts pageIds from (absolute and relative) links to pages (in slug and fileId syntax)
	 */
	private static function getPageIdsFromHrefs(array $hrefs): array {
		// slug may only contain ascii characters
		$slugFragmentSuffix = '(?:[?#].*)?$/';
		$slugPagePathRegex = '/\/[\x00-\x7F]+\-([0-9]+)' . $slugFragmentSuffix;
		$noSlugFragmentSuffix = '(?:[&#].*)?$/';
		$noSlugPagePathRegex = '/^.*[^?]+\?fileId=([0-9]+)' . $noSlugFragmentSuffix;

		$pageIds = [];
		foreach ($hrefs as $href) {
			if (preg_match($slugPagePathRegex, $href, $matches)) {
				$pageIds[] = (int)$matches[1];
			} elseif (preg_match($noSlugPagePathRegex, $href, $matches)) {
				$pageIds[] = (int)$matches[1];
			}
		}

		return $pageIds;
	}

	/**
	 * @throws CommonMarkException
	 */
	public static function getLinkedPageIds(Collective $collective, string $content, array $trustedDomains = []): array {
		$links = self::getLinksFromContent($content);
		$collectiveHrefs = self::getHrefsToCollectiveFromLinks($links, $collective, $trustedDomains);
		$pageIds = self::getPageIdsFromHrefs($collectiveHrefs);

		return array_unique($pageIds, SORT_NUMERIC);
	}

	/**
	 * Replace callout syntax `:!: <callout text>` with ours (`::: warning\n<callout text>\n\n:::`)
	 */
	public static function processCallouts(string $content): string {
		$lines = explode("\n", $content);
		$result = [];

		foreach ($lines as &$line) {
			if (preg_match('/^:!:\s+(.+)$/', $line, $matches)) {
				$calloutText = trim($matches[1]);
				$result[] = '::: warn';
				$result[] = $calloutText;
				$result[] = '';
				$result[] = ':::';
			} else {
				$result[] = $line;
			}
		}
		return implode("\n", $result);
	}
	public static function processPlaceholders(string $content, array $vars): string {
		$search = [];
		$replace = [];

		foreach ($vars as $key => $value) {
			if (stripos($content, '{{' . $key . '}}') !== false) {
				$search[] = '{{' . $key . '}}';
				$replace[] = (string)$value;
			}
		}

		if ($search === []) {
			return $content;
		}

		$skipLines = [];
		$walker = self::getDocumentWalker($content);
		while ($event = $walker->next()) {
			if (!$event->isEntering()) {
				continue;
			}
			$node = $event->getNode();
			if ($node instanceof FencedCode || $node instanceof IndentedCode) {
				$start = $node->getStartLine();
				$end = $node->getEndLine();
				if ($start === null || $end === null) {
					continue;
				}
				for ($line = $start; $line <= $end; $line++) {
					$skipLines[$line] = true;
				}
			}
		}

		$lines = explode("\n", $content);
		foreach ($lines as $index => $line) {
			if (isset($skipLines[$index + 1])) {
				continue;
			}
			$lines[$index] = str_ireplace($search, $replace, $line);
		}

		return implode("\n", $lines);
	}
}
