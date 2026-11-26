<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Controller;

use OCA\Collectives\Db\CollectiveShare;
use OCA\Collectives\ResponseDefinitions;
use OCA\Collectives\Service\CollectiveService;
use OCA\Collectives\Service\CollectiveShareService;
use OCA\Collectives\Service\PageService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Provides access to collective and page shares.
 *
 * @psalm-import-type CollectivesCollectiveShare from ResponseDefinitions
 */
class ShareController extends OCSController {
	use OCSExceptionHelper;
	use UserTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private CollectiveService $collectiveService,
		private PageService $pageService,
		private CollectiveShareService $shareService,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get collective and page shares of a collective
	 *
	 * Users with share permission get the shares of all members, others only their own.
	 * Tokens are only returned to users that can delete the share: the owner and collective admins.
	 *
	 * @param int $collectiveId ID of the collective
	 * @param int|null $pageId Only return shares of this page, 0 for the collective itself
	 *
	 * @return DataResponse<Http::STATUS_OK, list<CollectivesCollectiveShare>, array{}>
	 * @throws OCSForbiddenException Not permitted
	 * @throws OCSNotFoundException Collective or page not found
	 *
	 * 200: Shares returned
	 */
	#[NoAdminRequired]
	public function getCollectiveShares(int $collectiveId, ?int $pageId = null): DataResponse {
		$share = $this->handleErrorResponse(function () use ($collectiveId, $pageId): array {
			$uid = $this->getUid();
			$collective = $this->collectiveService->getCollective($collectiveId, $uid);
			return $this->shareService->getSharesByCollective($uid, $collective, $pageId);
		}, $this->logger);
		return new DataResponse($share);
	}

	/**
	 * Create a collective share
	 *
	 * @param int $collectiveId ID of the collective
	 * @param string|null $password Optional password for the share
	 * @param string $label Optional label for the share (max. 255 characters)
	 *
	 * @return DataResponse<Http::STATUS_OK, CollectivesCollectiveShare, array{}>
	 * @throws OCSForbiddenException Not permitted
	 * @throws OCSNotFoundException Collective or page not found
	 * @throws OCSBadRequestException Label too long
	 *
	 * 200: Share created
	 */
	#[NoAdminRequired]
	public function createCollectiveShare(int $collectiveId, ?string $password = null, string $label = ''): DataResponse {
		return $this->createPageShare($collectiveId, 0, $password, $label);
	}

	/**
	 * Update a collective share
	 *
	 * @param int $collectiveId ID of the collective
	 * @param string $token Token of the share
	 * @param bool $editable Whether share has edit permissions
	 * @param string|null $password Optional password for the share
	 * @param string|null $expirationDate Expiration date (YYYY-MM-DD), empty string to remove it, null to keep it unchanged
	 * @param string|null $label Label for the share (max. 255 characters), empty string to remove it, null to keep it unchanged
	 *
	 * @return DataResponse<Http::STATUS_OK, CollectivesCollectiveShare, array{}>
	 * @throws OCSForbiddenException Not permitted
	 * @throws OCSNotFoundException Collective, page or share not found
	 * @throws OCSBadRequestException Invalid expiration date or label too long
	 *
	 * 200: Share updated
	 */
	#[NoAdminRequired]
	public function updateCollectiveShare(int $collectiveId, string $token, bool $editable, ?string $password = null, ?string $expirationDate = null, ?string $label = null): DataResponse {
		return $this->updatePageShare($collectiveId, 0, $token, $editable, $password, $expirationDate, $label);
	}

	/**
	 * Delete a collective share
	 *
	 * The owner of the share and collective admins can delete it.
	 *
	 * @param int $collectiveId ID of the collective
	 * @param string $token Token of the share
	 *
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws OCSForbiddenException Not permitted
	 * @throws OCSNotFoundException Collective or share not found
	 *
	 * 200: Share deleted
	 */
	#[NoAdminRequired]
	public function deleteCollectiveShare(int $collectiveId, string $token): DataResponse {
		return $this->deletePageShare($collectiveId, 0, $token);
	}

	/**
	 * Create a page share
	 *
	 * @param int $collectiveId ID of the collective
	 * @param int $pageId ID of the page
	 * @param string|null $password Optional password for the share
	 * @param string $label Optional label for the share (max. 255 characters)
	 *
	 * @return DataResponse<Http::STATUS_OK, CollectivesCollectiveShare, array{}>
	 * @throws OCSForbiddenException Not permitted
	 * @throws OCSNotFoundException Collective or page not found
	 * @throws OCSBadRequestException Label too long
	 *
	 * 200: Share created
	 */
	#[NoAdminRequired]
	public function createPageShare(int $collectiveId, int $pageId = 0, ?string $password = null, string $label = ''): DataResponse {
		$share = $this->handleErrorResponse(function () use ($collectiveId, $pageId, $password, $label): CollectiveShare {
			$uid = $this->getUid();
			$collective = $this->collectiveService->getCollective($collectiveId, $uid);
			$pageInfo = null;
			if ($pageId !== 0) {
				$pageInfo = $this->pageService->pageToSubFolder($collectiveId, $pageId, $uid);
			}
			return $this->shareService->createShare($uid, $collective, $pageInfo, $password, $label);
		}, $this->logger);
		return new DataResponse($share);
	}

	/**
	 * Update a page share
	 *
	 * @param int $collectiveId ID of the collective
	 * @param int $pageId ID of the page
	 * @param string $token Token of the share
	 * @param bool $editable Whether share has edit permissions
	 * @param string|null $password Optional password for the share
	 * @param string|null $expirationDate Expiration date (YYYY-MM-DD), empty string to remove it, null to keep it unchanged
	 * @param string|null $label Label for the share (max. 255 characters), empty string to remove it, null to keep it unchanged
	 *
	 * @return DataResponse<Http::STATUS_OK, CollectivesCollectiveShare, array{}>
	 * @throws OCSForbiddenException Not permitted
	 * @throws OCSNotFoundException Collective, page or share not found
	 * @throws OCSBadRequestException Invalid expiration date or label too long
	 *
	 * 200: Share updated
	 */
	#[NoAdminRequired]
	public function updatePageShare(int $collectiveId, int $pageId, string $token, bool $editable, ?string $password = null, ?string $expirationDate = null, ?string $label = null): DataResponse {
		$share = $this->handleErrorResponse(function () use ($collectiveId, $pageId, $token, $editable, $password, $expirationDate, $label): CollectiveShare {
			$uid = $this->getUid();
			$collective = $this->collectiveService->getCollective($collectiveId, $uid);
			$pageInfo = null;
			if ($pageId !== 0) {
				$pageInfo = $this->pageService->findByFileId($collectiveId, $pageId, $uid);
			}
			return $this->shareService->updateShare($uid, $collective, $pageInfo, $token, $editable, $password, $expirationDate, $label);
		}, $this->logger);
		return new DataResponse($share);
	}

	/**
	 * Delete a page share
	 *
	 * The owner of the share and collective admins can delete it.
	 *
	 * @param int $collectiveId ID of the collective
	 * @param int $pageId ID of the page
	 * @param string $token Token of the share
	 *
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws OCSForbiddenException Not permitted
	 * @throws OCSNotFoundException Collective, page or share not found
	 *
	 * 200: Share deleted
	 */
	#[NoAdminRequired]
	public function deletePageShare(int $collectiveId, int $pageId, string $token): DataResponse {
		$this->handleErrorResponse(function () use ($collectiveId, $pageId, $token): void {
			$uid = $this->getUid();
			$collective = $this->collectiveService->getCollective($collectiveId, $uid);
			$this->shareService->deleteShare($uid, $collective, $pageId, $token);
		}, $this->logger);
		return new DataResponse([]);
	}
}
