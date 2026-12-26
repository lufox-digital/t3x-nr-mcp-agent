<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\AltText;

use Netresearch\NrLlm\Service\Tool\Vision\ImageDownscalerInterface;
use Throwable;
use TYPO3\CMS\Core\Imaging\ImageManipulation\Area;
use TYPO3\CMS\Core\Imaging\ImageManipulation\CropVariantCollection;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileReference;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use TYPO3\CMS\Core\Resource\ResourceFactory;

/**
 * The image of one reference as the chat uses it (ADR-026), always with the
 * reference's crop: a small preview for the backend, and a scaled copy for
 * the model, never the original file. The copy goes to the model only where
 * the provider can see images and the image policy (the privacy setting
 * "Bildanalyse") lets it go; otherwise the card says why the image itself was
 * not looked at.
 */
class AltTextImage
{
    /** The image was not sent: the provider cannot see images. */
    public const NOTE_NO_VISION = 'noVision';

    /** The image was not sent: it could not be read or scaled. */
    public const NOTE_UNREADABLE = 'unreadable';

    /** The longest side of the copy the model gets. */
    private const MODEL_SIZE = 1024;

    /** The longest side of the preview in the chat. */
    private const PREVIEW_WIDTH = 320;

    private const PREVIEW_HEIGHT = 240;

    public function __construct(
        private readonly ResourceFactory $resourceFactory,
        private readonly AltTextImagePolicyInterface $policy,
        private readonly ImageDownscalerInterface $downscaler,
    ) {}

    /** The URL of the backend preview, empty where there is none. */
    public function previewUrl(int $referenceUid): string
    {
        $processed = $this->preview($referenceUid);

        return $processed instanceof ProcessedFile ? (string) $processed->getPublicUrl() : '';
    }

    /**
     * Why the model will not see the image, as the card keeps it: a note
     * code, empty when it will, and the folder it names where the image lies
     * in a folder whose images are never sent. Asked when the card is
     * written, from what the provider reports, and decided as modelBlock()
     * decides it: the note is empty exactly when a copy can be sent.
     *
     * @return array{imageNote: string, imageNoteFolder?: string}
     */
    public function cardNote(int $referenceUid, bool $vision): array
    {
        $prepared = $this->prepared($referenceUid, $vision);

        return $prepared['folder'] === ''
            ? ['imageNote' => $prepared['note']]
            : ['imageNote' => $prepared['note'], 'imageNoteFolder' => $prepared['folder']];
    }

    /**
     * The scaled copy as a content block for the model ('image_url' with a
     * data URI), or null when it may not or cannot be sent.
     *
     * @return array{type: string, image_url: array{url: string}}|null
     */
    public function modelBlock(int $referenceUid, bool $vision): ?array
    {
        return $this->prepared($referenceUid, $vision)['block'];
    }

    /**
     * The copy for the model and the note that goes with it. nr-llm makes the
     * copy: a PNG or JPEG of at most MODEL_SIZE pixels without the metadata of
     * the file, such as the GPS position of a photo (nr-llm ADR-338). A file
     * the image processor cannot convert, an SVG for example, is not sent.
     *
     * The privacy setting is asked first: an image the settings keep back
     * is named as such also where the provider could not see it anyway, as
     * the settings are the reason that holds whatever the provider.
     *
     * @return array{note: string, folder: string, block: array{type: string, image_url: array{url: string}}|null}
     */
    private function prepared(int $referenceUid, bool $vision): array
    {
        $reference = $this->reference($referenceUid);
        $refusal   = $reference instanceof FileReference ? $this->policy->refusal($reference) : null;
        if ($refusal instanceof AltTextImageRefusal) {
            return ['note' => $refusal->note, 'folder' => $refusal->folder, 'block' => null];
        }

        if (!$vision) {
            return ['note' => self::NOTE_NO_VISION, 'folder' => '', 'block' => null];
        }

        if (!$reference instanceof FileReference) {
            return ['note' => self::NOTE_UNREADABLE, 'folder' => '', 'block' => null];
        }

        $dataUri = $this->copy($reference);

        return $dataUri === null
            ? ['note' => self::NOTE_UNREADABLE, 'folder' => '', 'block' => null]
            : ['note' => '', 'folder' => '', 'block' => ['type' => 'image_url', 'image_url' => ['url' => $dataUri]]];
    }

    private function copy(FileReference $reference): ?string
    {
        try {
            $file = $reference->getOriginalFile();

            return $file->exists() ? $this->downscaler->dataUri($file, self::MODEL_SIZE, $this->crop($reference, $file)) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function preview(int $referenceUid): ?ProcessedFile
    {
        $reference = $this->reference($referenceUid);
        if (!$reference instanceof FileReference) {
            return null;
        }

        try {
            $file = $reference->getOriginalFile();
            if (!$file->exists()) {
                return null;
            }

            $configuration = ['maxWidth' => self::PREVIEW_WIDTH, 'maxHeight' => self::PREVIEW_HEIGHT];
            $crop          = $this->crop($reference, $file);
            if ($crop instanceof Area) {
                $configuration['crop'] = $crop;
            }

            return $file->process(ProcessedFile::CONTEXT_IMAGECROPSCALEMASK, $configuration);
        } catch (Throwable) {
            return null;
        }
    }

    /** The part of the image the reference shows, in pixels of the file; null for all of it. */
    private function crop(FileReference $reference, File $file): ?Area
    {
        $crop = $reference->getProperty('crop');
        $area = CropVariantCollection::create(is_string($crop) ? $crop : '')->getCropArea();

        return $area->isEmpty() ? null : $area->makeAbsoluteBasedOnFile($file);
    }

    private function reference(int $referenceUid): ?FileReference
    {
        try {
            return $this->resourceFactory->getFileReferenceObject($referenceUid);
        } catch (Throwable) {
            return null;
        }
    }
}
