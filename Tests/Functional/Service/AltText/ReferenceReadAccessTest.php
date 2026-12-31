<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Functional\Service\AltText;

use Netresearch\NrMcpAgent\Service\AltText\ReferenceReadAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Whether a user may see the record an image is used in. The answer is what
 * TYPO3 reads from the database, live and in a draft workspace, so there is no
 * unit test beside this one. The drafts are made by the DataHandler, as an
 * editor makes them.
 *
 * The editor may read page 10 and not page 20, and is a member of the
 * workspace 1.
 */
#[CoversClass(ReferenceReadAccess::class)]
final class ReferenceReadAccessTest extends FunctionalTestCase
{
    private const ADMIN = 1;

    private const EDITOR = 11;

    /** The use of an image in the element 1 on page 10. */
    private const ALLOWED = 1;

    /** The use of an image in the element 2 on page 20. */
    private const FORBIDDEN = 2;

    protected array $coreExtensionsToLoad = ['filelist', 'workspaces'];

    protected array $testExtensionsToLoad = [
        'netresearch/nr-vault',
        'netresearch/nr-llm',
        'netresearch/nr-mcp-agent',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/change_view.csv');
        $this->getConnectionPool()->getConnectionForTable('sys_workspace')->update('sys_workspace', ['members' => 'be_users_11,be_users_1'], ['uid' => 1]);
        // The fixture has a version of the element 1 already.
        $this->getConnectionPool()->getConnectionForTable('tt_content')->delete('tt_content', ['uid' => 4]);
        $this->getConnectionPool()->getConnectionForTable('sys_file')->insert('sys_file', ['uid' => 7, 'pid' => 0, 'storage' => 1, 'identifier' => '/bild.png', 'name' => 'bild.png', 'type' => 2]);
        $this->getConnectionPool()->getConnectionForTable('tt_content')->executeStatement('UPDATE tt_content SET image = 1 WHERE uid IN (1, 2)');
        $this->addReference(self::ALLOWED, 1, 10);
        $this->addReference(self::FORBIDDEN, 2, 20);
    }

    private function addReference(int $uid, int $element, int $page): void
    {
        $this->getConnectionPool()->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'uid' => $uid, 'pid' => $page, 'uid_local' => 7, 'tablenames' => 'tt_content', 'fieldname' => 'image', 'uid_foreign' => $element,
        ]);
    }

    private function actingAs(int $uid, int $workspace): BackendUserAuthentication
    {
        $user               = $this->setUpBackendUser($uid);
        $user->workspace    = $workspace;
        $GLOBALS['BE_USER'] = $user;
        $GLOBALS['LANG']    = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($user);

        return $user;
    }

    /**
     * @param array<string, array<int, array<string, int>>> $commands
     */
    private function inTheDraft(array $commands): void
    {
        $this->actingAs(self::ADMIN, 1);
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([], $commands);
        $handler->process_cmdmap();
        self::assertSame([], $handler->errorLog);
    }

    private function mayRead(int $reference, int $workspace): bool
    {
        return $this->get(ReferenceReadAccess::class)->mayRead($this->actingAs(self::EDITOR, $workspace), $reference);
    }

    #[Test]
    public function thePageOfTheRecordDecides(): void
    {
        foreach ([0, 1] as $workspace) {
            self::assertTrue($this->mayRead(self::ALLOWED, $workspace));
            self::assertFalse($this->mayRead(self::FORBIDDEN, $workspace));
        }
    }

    #[Test]
    public function anElementMovedInTheDraftIsReadOnTheNewPageThereAndOnTheOldOneLive(): void
    {
        $this->inTheDraft(['tt_content' => [1 => ['move' => 20], 2 => ['move' => 10]]]);

        self::assertSame(
            ['to the page without the right' => false, 'to the page with the right' => true],
            ['to the page without the right' => $this->mayRead(self::ALLOWED, 1), 'to the page with the right' => $this->mayRead(self::FORBIDDEN, 1)],
        );
        self::assertTrue($this->mayRead(self::ALLOWED, 0));
        self::assertFalse($this->mayRead(self::FORBIDDEN, 0));
    }

    /** Deleted in a draft only is not deleted: the right on the page decides, as for a page. */
    #[Test]
    public function aUseOfAnImageDeletedInTheDraftKeepsTheRightsOfItsRecord(): void
    {
        $this->inTheDraft(['sys_file_reference' => [self::ALLOWED => ['delete' => 1], self::FORBIDDEN => ['delete' => 1]]]);

        self::assertTrue($this->mayRead(self::ALLOWED, 1));
        self::assertFalse($this->mayRead(self::FORBIDDEN, 1));
    }

    #[Test]
    public function aUseOfAnImageThatIsNewInTheDraftHasTheRightsOfItsRecord(): void
    {
        $this->addReference(3, 1, 10);
        $this->addReference(4, 2, 20);
        $this->getConnectionPool()->getConnectionForTable('sys_file_reference')->executeStatement(
            'UPDATE sys_file_reference SET t3ver_wsid = 1, t3ver_state = 1 WHERE uid IN (3, 4)',
        );

        self::assertTrue($this->mayRead(3, 1));
        self::assertFalse($this->mayRead(4, 1));
    }

    /** What is gone cannot be a missing right. */
    #[Test]
    public function aDeletedUseOfAnImageAndADeletedRecordAreNoMissingRight(): void
    {
        $this->getConnectionPool()->getConnectionForTable('sys_file_reference')->update('sys_file_reference', ['deleted' => 1], ['uid' => self::ALLOWED]);
        $this->getConnectionPool()->getConnectionForTable('tt_content')->update('tt_content', ['deleted' => 1], ['uid' => 2]);

        self::assertTrue($this->mayRead(self::ALLOWED, 0));
        self::assertTrue($this->mayRead(self::FORBIDDEN, 0));
        self::assertTrue($this->mayRead(99, 0));
    }

    #[Test]
    public function withoutTheRightToSelectTheTableTheRecordIsNotRead(): void
    {
        $this->getConnectionPool()->getConnectionForTable('be_groups')->update('be_groups', ['tables_select' => 'pages', 'tables_modify' => 'pages'], ['uid' => 5]);

        self::assertFalse($this->mayRead(self::ALLOWED, 0));
    }
}
