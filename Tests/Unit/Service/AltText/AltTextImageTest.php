<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Unit\Service\AltText;

use Netresearch\NrLlm\Service\Tool\Vision\ImageDownscalerInterface;
use Netresearch\NrMcpAgent\Service\AltText\AltTextImage;
use Netresearch\NrMcpAgent\Service\AltText\AltTextImagePolicyInterface;
use Netresearch\NrMcpAgent\Service\AltText\AltTextImageRefusal;
use Netresearch\NrMcpAgent\Service\AltText\ImageAnalysisPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Imaging\ImageManipulation\Area;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileReference;
use TYPO3\CMS\Core\Resource\ResourceFactory;

/**
 * The image the model gets of one reference (ADR-026): a raster copy of at
 * most 1024 pixels, never the original and never an SVG, and the card's note
 * says so exactly when no copy goes to the model. The privacy setting
 * "Bildanalyse" decides before anything is processed, and its reason wins.
 */
#[CoversClass(AltTextImage::class)]
final class AltTextImageTest extends TestCase
{
    /** @var list<array{File, int, Area|null}> what nr-llm was asked for */
    private array $asked = [];

    private function image(?string $dataUri = 'data:image/jpeg;base64,QUJD', bool $exists = true, ?AltTextImageRefusal $refusal = null, string $crop = ''): AltTextImage
    {
        $file = $this->createMock(File::class);
        $file->method('exists')->willReturn($exists);
        $file->method('getProperty')->willReturnMap([['width', 200], ['height', 100]]);
        // The model never gets the file or a copy this class made on its own.
        $file->expects(self::never())->method('getContents');
        $file->expects(self::never())->method('process');
        $reference = $this->createMock(FileReference::class);
        $reference->method('getOriginalFile')->willReturn($file);
        $reference->method('getProperty')->willReturn($crop);
        $factory = $this->createMock(ResourceFactory::class);
        $factory->method('getFileReferenceObject')->willReturn($reference);
        $policy = $this->createMock(AltTextImagePolicyInterface::class);
        $policy->method('refusal')->willReturn($refusal);
        $downscaler = $this->createMock(ImageDownscalerInterface::class);
        $downscaler->method('dataUri')->willReturnCallback(function (File $file, int $maxEdge, ?Area $crop = null) use ($dataUri): ?string {
            $this->asked[] = [$file, $maxEdge, $crop];

            return $dataUri;
        });

        return new AltTextImage($factory, $policy, $downscaler);
    }

    #[Test]
    public function theModelGetsNrLlmsCopyOfAtMost1024Pixels(): void
    {
        $image = $this->image();

        self::assertSame(['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,QUJD']], $image->modelBlock(7, true));
        self::assertSame('', $image->cardNote(7, true)['imageNote']);
        self::assertSame(1024, $this->asked[0][1]);
        self::assertNull($this->asked[0][2]);
    }

    #[Test]
    public function theModelGetsThePartTheReferenceShows(): void
    {
        $crop = json_encode(['default' => ['cropArea' => ['x' => 0.5, 'y' => 0, 'width' => 0.5, 'height' => 1]]], JSON_THROW_ON_ERROR);

        $this->image(crop: $crop)->modelBlock(7, true);

        self::assertEquals(new Area(100, 0, 100, 100), $this->asked[0][2]);
    }

    /** An SVG the image processor did not convert is not sent, and the card says the image was not looked at. */
    #[Test]
    public function anSvgIsNeverSentAndTheCardSaysSo(): void
    {
        $image = $this->image(null);

        self::assertNull($image->modelBlock(7, true));
        self::assertSame(AltTextImage::NOTE_UNREADABLE, $image->cardNote(7, true)['imageNote']);
    }

    #[Test]
    public function anUnreadableFileIsNotSentAndTheCardSaysSo(): void
    {
        $image = $this->image(exists: false);

        self::assertNull($image->modelBlock(7, true));
        self::assertSame(AltTextImage::NOTE_UNREADABLE, $image->cardNote(7, true)['imageNote']);
    }

    #[Test]
    public function aProviderWithoutVisionGetsNoImage(): void
    {
        $image = $this->image();

        self::assertNull($image->modelBlock(7, false));
        self::assertSame(AltTextImage::NOTE_NO_VISION, $image->cardNote(7, false)['imageNote']);
        self::assertSame([], $this->asked);
    }

    /** The card shows the code alone where nothing is missing or no folder is named. */
    #[Test]
    public function theCardNoteOfASentImageIsEmpty(): void
    {
        self::assertSame(['imageNote' => ''], $this->image()->cardNote(7, true));
    }

    #[Test]
    public function withImageAnalysisOffNothingIsProcessedOrSent(): void
    {
        $image = $this->image(refusal: new AltTextImageRefusal(ImageAnalysisPolicy::NOTE_ANALYSIS_OFF));

        self::assertNull($image->modelBlock(7, true));
        self::assertSame(['imageNote' => ImageAnalysisPolicy::NOTE_ANALYSIS_OFF], $image->cardNote(7, true));
        self::assertSame([], $this->asked);
    }

    /** The settings are the reason that holds whatever the provider can see, so they are named over "no vision". */
    #[Test]
    public function theSettingsReasonIsNamedAlsoWhereTheProviderCannotSeeImages(): void
    {
        $image = $this->image(refusal: new AltTextImageRefusal(ImageAnalysisPolicy::NOTE_ANALYSIS_OFF));

        self::assertSame(ImageAnalysisPolicy::NOTE_ANALYSIS_OFF, $image->cardNote(7, false)['imageNote']);
    }

    #[Test]
    public function anImageInAnExcludedFolderIsNotSentAndTheCardNamesTheFolder(): void
    {
        $image = $this->image(refusal: new AltTextImageRefusal(ImageAnalysisPolicy::NOTE_EXCLUDED_FOLDER, 'fileadmin/team/'));

        self::assertNull($image->modelBlock(7, true));
        self::assertSame(['imageNote' => ImageAnalysisPolicy::NOTE_EXCLUDED_FOLDER, 'imageNoteFolder' => 'fileadmin/team/'], $image->cardNote(7, true));
        self::assertSame([], $this->asked);
    }
}
