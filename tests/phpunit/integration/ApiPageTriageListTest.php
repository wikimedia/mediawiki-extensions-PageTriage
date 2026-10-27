<?php

namespace MediaWiki\Extension\PageTriage\Test;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\TextContent;
use MediaWiki\Extension\PageTriage\ArticleCompile\ArticleCompileAfcTag;
use MediaWiki\Extension\PageTriage\ArticleCompile\ArticleCompileProcessor;
use MediaWiki\Extension\PageTriage\ArticleMetadata;
use MediaWiki\Extension\PageTriage\PageTriage;
use MediaWiki\Extension\PageTriage\PageTriageUtil;
use MediaWiki\Extension\PageTriage\QueueRecord;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MediaWiki\Utils\MWTimestamp;
use MockHttpTrait;

/**
 * Tests the inclusion of the Draft namespace.
 *
 * @covers \MediaWiki\Extension\PageTriage\Api\ApiPageTriageList
 *
 * @group PageTriage
 * @group extensions
 * @group medium
 * @group Database
 */
class ApiPageTriageListTest extends PageTriageTestCase {

	use MockHttpTrait;
	use TempUserTestTrait;

	/** @var int */
	protected $draftNsId = 150;

	/**
	 * Setup draft namespace, set up tables.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->setUpForOresCopyvioTests();
	}

	/**
	 * Creating a page in Draft namespace adds it to the queue.
	 */
	public function testCreateDraftPage() {
		// Get initial queue length, for comparison.
		$originalList = $this->doApiRequest(
			[ 'action' => 'pagetriagelist', 'showunreviewed' => '1' ]
		);
		$originalPagesCount = count( $originalList[0]['pagetriagelist']['pages'] );

		// If we don't ask for it, a draft page shouldn't be returned.
		$this->insertPage( Title::makeTitle( $this->draftNsId, 'Test page 1' ) );
		$list1 = $this->doApiRequest( [ 'action' => 'pagetriagelist', 'showunreviewed' => '1' ] );
		$this->assertCount( $originalPagesCount, $list1[0]['pagetriagelist']['pages'] );

		// Request the Draft namespace.
		$list2 = $this->getPageTriageList();
		$this->assertArrayHasKey( 'title', $list2[0] );
		$this->assertSame( 'Draft:Test page 1', $list2[0][ 'title' ] );
	}

	/**
	 * Adding/changing AfC categories.
	 */
	public function testAfcTags() {
		$page = $this->insertPage( 'AfC test page', '', $this->draftNsId );
		$apiParams = [ 'afc_state' => ArticleCompileAfcTag::DECLINED ];

		// Initially there should be no declined drafts.
		$list1 = $this->getPageTriageList( $apiParams );
		$this->assertCount( 0, $list1 );

		// Add category.
		$this->insertPage( 'AfC test page', '[[Category:Declined AfC submissions]]',
			$this->draftNsId
		);

		// Check that the database was updated correctly.
		$pageTags = $this->getDb()->newSelectQueryBuilder()
			->select( '*' )
			->from( 'pagetriage_page_tags' )
			->join( 'pagetriage_tags', null, 'ptrt_tag_id = ptrpt_tag_id' )
			->where( [
				'ptrpt_page_id' => $page['id'],
				'ptrt_tag_name' => 'afc_state'
			] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$this->assertEquals( ArticleCompileAfcTag::DECLINED, $pageTags->current()->ptrpt_value );

		// Request the declined drafts.
		$list2 = $this->getPageTriageList( $apiParams );
		$this->assertArrayHasKey( 'title', $list2[0] );
		$this->assertSame( 'Draft:AfC test page', $list2[0][ 'title' ] );

		// Move the page out of the declined category, and it disappears from the list.
		$this->insertPage( 'AfC test page', '[[category:nop]]', $this->draftNsId );
		$list3 = $this->getPageTriageList( $apiParams );
		$this->assertCount( 0, $list3 );
	}

	/**
	 * Test cases where the user requests a afc page with a specific submission type
	 */
	public function testAfcTagsAndThatFilter() {
		$user = self::getTestUser()->getUser();
		$apiParams = [
			'afc_state' => ArticleCompileAfcTag::DECLINED,
			'recreated' => 1
		];

		$this->insertPage( 'Normal Unsubmitted Page', '', $this->draftNsId );
		$this->insertPage( 'Declined Afc Page', '[[Category:Declined AfC submissions]]', $this->draftNsId );

		$recreatedPage = $this->insertPage( 'Recreated declined afc submission', 'some stuff', $this->draftNsId );

		$page = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $recreatedPage['title'] );

		$this->deletePage( $page, 'Test', $user );

		$recreatedPage = $this->insertPage(
			'Recreated declined afc submission',
			'[[Category:Declined AfC submissions]]',
			$this->draftNsId
		);

		$list = $this->getPageTriageList( $apiParams );

		$this->assertCount( 1, $list );
		$this->assertSame( 'Draft:Recreated declined afc submission', $list[0]['title'] );
	}

	/**
	 * When there are multiple AfC categories on the page.
	 */
	public function testMultiAfcCategories() {
		// Insert pending and under review categories
		$this->insertPage(
			'AfC test page',
			'[[Category:Pending AfC submissions]][[Category:Pending AfC submissions being reviewed now]]',
			$this->draftNsId
		);
		// Should be in the Pending feed.
		$list = $this->getPageTriageList( [ 'afc_state' => ArticleCompileAfcTag::UNDER_REVIEW ] );
		$this->assertArrayHasKey( 'title', $list[0] );
		$this->assertSame( 'Draft:AfC test page', $list[0][ 'title' ] );

		// Should still be in Pending feed if categories are in the opposite order.
		// Also Declined category should be ignored, since Pending has higher priority.
		$this->insertPage(
			'AfC test page',
			'[[Category:Declined AfC submissions]][[Category:Pending AfC submissions being reviewed now]]'
				. '[[Category:Pending AfC submissions]]',
			$this->draftNsId
		);
		$list = $this->getPageTriageList( [ 'afc_state' => ArticleCompileAfcTag::UNDER_REVIEW ] );
		$this->assertArrayHasKey( 'title', $list[0] );
		$this->assertSame( 'Draft:AfC test page', $list[0][ 'title' ] );
	}

	/**
	 * Getting unsubmitted drafts (not in related category).
	 */
	public function testUnsubmittedDrafts() {
		$apiParams = [ 'afc_state' => ArticleCompileAfcTag::UNSUBMITTED ];

		$originalUnsubmittedCount = count( $this->getPageTriageList( $apiParams ) );

		// Create a draft page.
		$this->insertPage( 'Test page 2', '', $this->draftNsId );

		// There should be one more unsubmitted draft.
		$this->assertCount(
			$originalUnsubmittedCount + 1,
			$this->getPageTriageList( $apiParams )
		);

		// Add valid category.
		$this->insertPage( 'Test page 2', '[[Category:Declined AfC submissions]]',
			$this->draftNsId
		);

		// Should now be back to the original count.
		$this->assertCount(
			$originalUnsubmittedCount,
			$this->getPageTriageList( $apiParams )
		);

		// Remove the category and the page should once again be 'unsubmitted'.
		$this->insertPage( 'Test page 2', '[[Category:Nop]]', $this->draftNsId );
		$this->assertCount(
			$originalUnsubmittedCount + 1,
			$this->getPageTriageList( $apiParams )
		);
	}

	/**
	 * Moving an existing page to the Draft namespace adds it to the queue.
	 * @covers \MediaWiki\Extension\PageTriage\Hooks::onPageMoveComplete()
	 */
	public function testMoveToDraftPage() {
		// Get the initial queue count.
		$originalPagesCount = count( $this->getPageTriageList() );

		// Move the page from mainspace to Draft.
		$from = Title::makeTitle( NS_MAIN, 'Test page 3' );
		$to = Title::makeTitle( $this->draftNsId, 'Test page 3' );
		$this->insertPage( $from );

		$this->getServiceContainer()
			->getMovePageFactory()
			->newMovePage( $from, $to )
			->move( static::getTestUser()->getUser(), '', false );

		// Check that the moved page is in the queue of unreviewed pages.
		$list = $this->getPageTriageList();
		$this->assertCount( $originalPagesCount + 1, $list );
		$this->assertArrayHasKey( 'title', $list[0] );
		$this->assertSame( 'Draft:Test page 3', $list[0][ 'title' ] );
	}

	/**
	 * Moving a page out of the Draft namespace removes it from the queue.
	 * @covers \MediaWiki\Extension\PageTriage\Hooks::onPageMoveComplete()
	 */
	public function testMoveFromDraftPage() {
		// Add a page to the Draft namespace.
		$from = Title::makeTitle( $this->draftNsId, 'Test page 4' );
		$to = Title::makeTitle( NS_MAIN, 'Mainspace page 4' );
		$this->insertPage( $from );

		// Get the queue count.
		$originalPagesCount = count( $this->getPageTriageList() );

		// Move the page to mainspace.
		$this->getServiceContainer()
			->getMovePageFactory()
			->newMovePage( $from, $to )
			->move( static::getTestUser()->getUser(), '', false );

		// Check that the queue has decremented by one.
		$this->assertCount(
			$originalPagesCount - 1,
			$this->getPageTriageList()
		);
	}

	/**
	 * Make sure mainspace pages by autopatrolled users are marked as reviewed and vice versa.
	 * @covers \MediaWiki\Extension\PageTriage\Hooks::addToPageTriageQueue()
	 */
	public function testAutopatrolledCreation() {
		$apiParams = [ 'namespace' => 0 ];

		// Make sure sysops are autopatrolled.
		$this->setGroupPermissions( 'sysop', 'autopatrol', true );

		// Then have a sysop insert a page.
		$this->insertPage( 'Mainspace test page 1', '' );

		// Should not be in unreviewed list
		$list = $this->getPageTriageList( $apiParams );

		// First check count($list) in case this test is ran standalone.
		$this->assertTrue( count( $list ) === 0 || $list[0]['title'] !== 'Mainspace test page 1' );

		// Create another page using a non-autopatrolled user.
		$user = static::getTestUser()->getUser();
		$this->insertPage( 'Mainspace test page 2', '', 0, $user );

		// Test page 2 *should* be in the queue (and at the top since it's the most recent).
		$list = $this->getPageTriageList( $apiParams );
		$this->assertEquals( 'Mainspace test page 2', $list[0]['title'] );
	}

	/**
	 * Make sure articles created from redirects are added to the queue.
	 * @covers \MediaWiki\Extension\PageTriage\Hooks::onRevisionFromEditComplete()
	 */
	public function testArticlesFromRedirects() {
		$apiParams = [ 'namespace' => 0 ];
		$pageTitle = 'Redirect test';

		// Make sure sysops are autopatrolled.
		$this->setGroupPermissions( 'sysop', 'autopatrol', true );

		// Then have a sysop insert a page.
		$this->insertPage( $pageTitle, '#REDIRECT [[Foo]]' );

		// Should not be in unreviewed list
		$list = $this->getPageTriageList( $apiParams );
		$this->assertTrue( count( $list ) === 0 || $list[0]['title'] !== $pageTitle );

		// Turn the redirect into an article using a non-autopatrolled user.
		$user = static::getTestUser()->getUser();
		$this->editPage( $pageTitle, 'My new article', '', 0, $user );

		// [[Redirect test]] should now be in the queue (and at the top since it's the most recent).
		$list = $this->getPageTriageList( $apiParams );
		$this->assertEquals( $pageTitle, $list[0]['title'] );
	}

	/**
	 * Verify that endpoint-specific API params are defined properly.
	 *
	 * @throws ApiUsageException
	 * @covers \MediaWiki\Extension\PageTriage\PageTriageUtil::getCommonApiParams()
	 */
	public function testApiParamsByEndpoint() {
		// Test invalid params to PageTriageList.
		$response = $this->doApiRequest( [
			'action' => 'pagetriagelist',
			'topreviewers' => '1',
		] );
		$this->assertEquals( 'Unrecognized parameter: topreviewers.',
			$response[0]['warnings']['main']['warnings'] );
		// Test valid param to PageTriageList.
		$response = $this->doApiRequest( [
			'action' => 'pagetriagelist',
			'offset' => '56789',
		] );
		$this->assertArrayNotHasKey( 'warnings', $response[0] );
	}

	/**
	 * Sorting drafts by submission date or date of decline.
	 */
	public function testSubmissionSortingByOldestReview() {
		$apiParams = [
			'dir' => 'oldestreview',
		];

		$originalTopPageList = $this->getPageTriageList( $apiParams );
		$this->assertSame( [], $originalTopPageList, 'Queue is currently empty' );

		// New draft in a relevant category.
		$page = $this->insertPage( 'Test page 5', '[[Category:Declined AfC submissions]]',
			$this->draftNsId
		);

		// Original top page should still be the top (or the new one, if none existed beforehand).
		$list = $this->getPageTriageList( $apiParams );
		$this->assertArrayHasKey( 'title', $list[0] );
		$this->assertSame( 'Draft:Test page 5', $list[0][ 'title' ] );

		// Manually set the reviewed at attribute to something really old.
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'pagetriage_page' )
			->set( [ 'ptrp_reviewed_updated' => $this->getDb()->timestamp( '20010115000000' ) ] )
			->where( [ 'ptrp_page_id' => $page['id'] ] )
			->caller( __METHOD__ )
			->execute();

		// Insert another draft in a relevant category.
		$this->insertPage( 'Draft:Test page 6', '[[Category:Pending AfC submissions]]',
			$this->draftNsId
		);

		// 'Test page 5' should be the oldest.
		$list = $this->getPageTriageList( $apiParams );
		$this->assertArrayHasKey( 'title', $list[0] );
		$this->assertSame( 'Draft:Test page 5', $list[0][ 'title' ] );
	}

	public function testSubmissionSortingByCreatedDate() {
		$oldest = $this->insertPage( 'Oldest created', '', $this->draftNsId );
		$this->insertPage( 'Page in the middle', '', $this->draftNsId );
		$newest = $this->insertPage( 'Newest created', '', $this->draftNsId );

		$apiParams = [ 'dir' => 'oldestfirst' ];
		$list = $this->getPageTriageList( $apiParams );
		$this->assertArrayHasKey( 'title', $list[0] );
		$this->assertSame( $oldest[ 'title' ]->getPrefixedText(), $list[0][ 'title' ] );

		$apiParams = [ 'dir' => 'newestfirst' ];
		$list = $this->getPageTriageList( $apiParams );
		$this->assertArrayHasKey( 'title', $list[0] );
		$this->assertSame( $newest[ 'title' ]->getPrefixedText(), $list[0][ 'title' ] );
	}

	public function testSubmissionSortingBySubmittedDate() {
		$clock = (int)wfTimestamp( TS_UNIX );

		$page1 = $this->insertPage( 'Oldest created', '', $this->draftNsId );
		MWTimestamp::setFakeTime( ++$clock );
		$page2 = $this->insertPage( 'Page in the middle', '', $this->draftNsId );
		MWTimestamp::setFakeTime( ++$clock );
		$page3 = $this->insertPage( 'Newest created', '', $this->draftNsId );
		MWTimestamp::setFakeTime( ++$clock );

		// Now submit them, in an order different than their creation date.
		// ptrp_reviewed_updated is a timestamp, only accurate to the second.
		// Adjust time for 1 second to avoid identical timestamps and a flaky test.
		$this->editPage( $page2[ 'title' ], '[[Category:Pending AfC submissions]]' );
		MWTimestamp::setFakeTime( ++$clock );
		$this->editPage( $page3[ 'title' ], '[[Category:Pending AfC submissions]]' );
		MWTimestamp::setFakeTime( ++$clock );
		$this->editPage( $page1[ 'title' ], '[[Category:Pending AfC submissions]]' );
		MWTimestamp::setFakeTime( ++$clock );

		$oldestSubmitted = $page2;
		$newestSubmitted = $page1;

		$apiParams = [ 'dir' => 'oldestreview' ];
		$list = $this->getPageTriageList( $apiParams );
		$this->assertArrayHasKey( 'title', $list[0] );
		$this->assertSame( $oldestSubmitted[ 'title' ]->getPrefixedText(), $list[0][ 'title' ] );

		$apiParams = [ 'dir' => 'newestreview' ];
		$list = $this->getPageTriageList( $apiParams );
		$this->assertArrayHasKey( 'title', $list[0] );
		$this->assertSame( $newestSubmitted[ 'title' ]->getPrefixedText(), $list[0][ 'title' ] );
	}

	public function testSubmissionWithNonTempUser() {
		$page = $this->insertPage( 'Page title', 'page text', $this->draftNsId );

		$apiParams = [ 'dir' => 'oldestfirst' ];
		$list = $this->getPageTriageList( $apiParams );

		$this->assertArrayHasKey( 'title', $list[0] );
		$this->assertSame( $page[ 'title' ]->getPrefixedText(), $list[0][ 'title' ] );
		$this->assertSame( false, $list[0][ 'creator_is_temp_account' ] );
	}

	public function testSubmissionWithTempUser() {
		$this->enableAutoCreateTempUser();
		$tempUser = $this->getServiceContainer()
			->getTempUserCreator()
			->create( null, new FauxRequest() )
			->getUser();
		$page = $this->insertPage( 'Page title', 'page text', $this->draftNsId, $tempUser );

		$apiParams = [ 'dir' => 'oldestfirst' ];
		$list = $this->getPageTriageList( $apiParams );

		$this->assertArrayHasKey( 'title', $list[0] );
		$this->assertSame( $page[ 'title' ]->getPrefixedText(), $list[0][ 'title' ] );
		$this->assertSame( true, $list[0][ 'creator_is_temp_account' ] );
	}

	public function testQueryOres() {
		$this->markTestSkippedIfExtensionNotLoaded( 'ORES' );
		$this->overrideConfigValue( 'OresModels', [
			'draftquality' => [ 'enabled' => true ],
			'articlequality' => [ 'enabled' => true ],
		] );
		$user = static::getTestUser()->getUser();
		$this->insertPage( 'Test page ores 1', 'some content', $this->draftNsId, $user );
		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( Title::makeTitle( $this->draftNsId, 'Test page ores 1' ) );
		$rev1 = $page->getLatest();

		$this->insertPage( 'Test page ores 2', 'some content', $this->draftNsId, $user );
		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( Title::makeTitle( $this->draftNsId, 'Test page ores 2' ) );
		$rev2 = $page->getLatest();

		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'ores_classification' )
			->row( [
				'oresc_model' => $this->ensureOresModel( 'articlequality' ),
				'oresc_probability' => 0.4,
				'oresc_rev' => $rev1,
				'oresc_class' => 1,
				'oresc_is_predicted' => 1,
			] )
			->caller( __METHOD__ )
			->execute();

		$this->setDraftQuality( $rev2, 2 );

		$list = $this->getPageTriageList();
		$this->assertGreaterThan( 1, count( $list ) );

		$list = $this->getPageTriageList( [ 'show_predicted_class_c' => true ] );
		$this->assertCount( 1, $list );
		$this->assertEquals( 'Draft:Test page ores 1', $list[0]['title'] );

		$list = $this->getPageTriageList( [ 'show_predicted_issues_spam' => true ] );
		$this->assertCount( 1, $list );
		$this->assertEquals( 'Draft:Test page ores 2', $list[0]['title'] );
	}

	public function testQueryOresBoundaries() {
		$this->markTestSkippedIfExtensionNotLoaded( 'ORES' );
		$this->overrideConfigValue( 'OresModels', [
			'draftquality' => [ 'enabled' => true ],
			'articlequality' => [ 'enabled' => true ],
		] );
		$user = static::getTestUser()->getUser();
		$this->insertPage( 'Test page ores 3', 'some content', $this->draftNsId, $user );
		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( Title::makeTitle( $this->draftNsId, 'Test page ores 3' ) );
		$rev1 = $page->getLatest();

		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'ores_classification' )
			->row( [
			'oresc_model' => $this->ensureOresModel( 'articlequality' ),
			'oresc_probability' => 0.5,
			'oresc_rev' => $rev1,
			'oresc_class' => 1,
			'oresc_is_predicted' => 1,
			] )
			->caller( __METHOD__ )
			->execute();
		$this->ensureOresModel( 'draftquality' );

		$list = $this->getPageTriageList();
		$this->assertCount( 1, $list, 'no filters' );

		$list = $this->getPageTriageList( [ 'show_predicted_class_b' => true ] );
		$this->assertCount( 1, $list, 'show class B' );
		$this->assertEquals( 'Draft:Test page ores 3', $list[0]['title'] );
		$this->assertEquals( 'B-class', $list[0]['ores_articlequality'] );

		$list = $this->getPageTriageList( [ 'show_predicted_class_c' => true ] );
		$this->assertCount( 0, $list, 'show class C ' );
	}

	public function testQueryOresCopyvio() {
		$this->markTestSkippedIfExtensionNotLoaded( 'ORES' );
		$this->overrideConfigValue( 'OresModels', [
			'draftquality' => [ 'enabled' => true ],
			'articlequality' => [ 'enabled' => true ],
		] );
		$this->ensureOresModel( 'draftquality' );
		$this->ensureOresModel( 'articlequality' );
		$this->ensureCopyvioTag();

		// DraftQuality: N/A
		$this->makeDraft( 'Page001' );
		// DraftQuality: OK
		$this->makeDraft( 'Page002', 1 );
		// DraftQuality: SPAM
		$this->makeDraft( 'Page003', 2 );
		// DraftQuality: N/A, Copyvio
		$this->makeDraft( 'Page004', false, true );
		// DraftQuality: OK, Copyvio
		$this->makeDraft( 'Page005', 1, true );
		// DraftQuality: SPAM, Copyvio
		$this->makeDraft( 'Page006', 2, true );

		$list = $this->getPageTriageList();
		$this->assertPages( [
			'Page001', 'Page002', 'Page003', 'Page004', 'Page005', 'Page006'
		], $list );

		$list = $this->getPageTriageList( [ 'show_predicted_issues_spam' => true ] );
		$this->assertPages( [ 'Page003', 'Page006' ], $list );

		$list = $this->getPageTriageList( [ 'show_predicted_issues_copyvio' => true ] );
		$this->assertPages( [ 'Page004', 'Page005', 'Page006' ], $list );

		$list = $this->getPageTriageList( [ 'show_predicted_issues_none' => true ] );
		$this->assertPages( [ 'Page001', 'Page002' ], $list );

		$list = $this->getPageTriageList(
			[ 'show_predicted_issues_none' => true, 'show_predicted_issues_copyvio' => true ] );
		$this->assertPages( [ 'Page001', 'Page002', 'Page004', 'Page005', 'Page006' ], $list );

		$list = $this->getPageTriageList(
			[ 'show_predicted_issues_spam' => true, 'show_predicted_issues_copyvio' => true ] );
		$this->assertPages( [ 'Page003', 'Page004', 'Page005', 'Page006' ], $list );
	}

	public function testFilterDateRange() {
		$user = self::getTestUser()->getUser();
		$page1 = $this->insertPage( 'DateRange20190215', 'Testing Date Range I', 0, $user );
		$page2 = $this->insertPage( 'DateRange20190715', 'Testing Date Range II', 0, $user );

		// Manually set the created at attribute to older dates.
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'pagetriage_page' )
			->set( [ 'ptrp_created' => $this->getDb()->timestamp( '20190215000000' ) ] )
			->where( [ 'ptrp_page_id' => $page1['id'] ] )
			->caller( __METHOD__ )
			->execute();

		$this->getDb()->newUpdateQueryBuilder()
			->update( 'pagetriage_page' )
			->set( [ 'ptrp_created' => $this->getDb()->timestamp( '20190715233000' ) ] )
			->where( [ 'ptrp_page_id' => $page2['id'] ] )
			->caller( __METHOD__ )
			->execute();

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'date_range_from' => '20190216000000'
		] );
		$this->assertPages( [ 'DateRange20190715' ], $list,
			'Pages to date' );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'date_range_to' => '20190215235959'
		] );
		$this->assertPages( [ 'DateRange20190215' ], $list,
			'Pages to date' );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'date_range_from' => '20190105000000',
			'date_range_to' => '20190714235959'
		] );
		$this->assertPages( [ 'DateRange20190215' ], $list,
			'Pages to date' );
	}

	public function testKeywordSearch() {
		$page1 = $this->insertPage( 'KeywordSearchFoo', 'Testing Foo Keyword Search ', $this->draftNsId );
		$page2 = $this->insertPage( 'KeywordSearchBar', 'Testing bar Keyword Search ', $this->draftNsId );

		$apiParams = [ 'keyword' => "Foo" ];
		$list = $this->getPageTriageList( $apiParams );
		$this->assertPages( [ 'KeywordSearchFoo' ], $list, 'Keyword search' );

		$apiParams = [ 'keyword' => "bar" ];
		$list = $this->getPageTriageList( $apiParams );
		$this->assertPages( [ 'KeywordSearchBar' ], $list, 'Keyword search' );
	}

	public function testHideOwnPages() {
		$viewer = self::getTestUser()->getUser();
		$other = self::getMutableTestUser()->getUser();

		$this->makeDraft( 'HideOwnMine', false, false, $viewer );
		$this->makeDraft( 'HideOwnTheirs', false, false, $other );

		$unfilteredTitles = $this->pageTitlesFromList( $this->getPageTriageList() );
		$this->assertContains( 'HideOwnMine', $unfilteredTitles, 'No exclude includes own page' );
		$this->assertContains( 'HideOwnTheirs', $unfilteredTitles, 'No exclude includes other page' );

		$listParams = [
			'action' => 'pagetriagelist',
			'showunreviewed' => '1',
			'namespace' => $this->draftNsId,
			'hideownpages' => '1',
			'limit' => 200,
		];
		$asViewerTitles = $this->pageTitlesFromList(
			$this->doApiRequest( $listParams, null, false, $viewer )[0]['pagetriagelist']['pages']
		);
		$this->assertNotContains( 'HideOwnMine', $asViewerTitles, 'Hide pages created by the requesting user' );
		$this->assertContains( 'HideOwnTheirs', $asViewerTitles, 'Keep pages created by someone else' );

		$asOtherTitles = $this->pageTitlesFromList(
			$this->doApiRequest( $listParams, null, false, $other )[0]['pagetriagelist']['pages']
		);
		$this->assertContains( 'HideOwnMine', $asOtherTitles, 'Keep pages created by someone else' );
		$this->assertNotContains(
			'HideOwnTheirs', $asOtherTitles, 'Hide pages created by a different requesting user'
		);

		$statsParams = [
			'action' => 'pagetriagestats',
			'showunreviewed' => '1',
			'namespace' => $this->draftNsId,
		];
		$countWithout = $this->doApiRequest( $statsParams, null, false, $viewer )[0]
			['pagetriagestats']['stats']['filteredarticle'];
		$countWith = $this->doApiRequest( $statsParams + [ 'hideownpages' => '1' ], null, false, $viewer )[0]
			['pagetriagestats']['stats']['filteredarticle'];
		$this->assertSame(
			$countWithout - 1,
			$countWith,
			'Stats count drops by the viewer-created page'
		);

		$this->makeDraft(
			'HideOwnMinePending',
			false,
			false,
			$viewer,
			'[[Category:Pending AfC submissions]]'
		);
		$this->makeDraft(
			'HideOwnTheirsPending',
			false,
			false,
			$other,
			'[[Category:Pending AfC submissions]]'
		);

		$pendingTitles = $this->pageTitlesFromList(
			$this->doApiRequest( [
				'action' => 'pagetriagelist',
				'showunreviewed' => '1',
				'namespace' => $this->draftNsId,
				'afc_state' => ArticleCompileAfcTag::PENDING,
				'hideownpages' => '1',
				'limit' => 200,
			], null, false, $viewer )[0]['pagetriagelist']['pages']
		);
		$this->assertNotContains(
			'HideOwnMinePending',
			$pendingTitles,
			'Hide own pages stacks with AfC pending state'
		);
		$this->assertContains(
			'HideOwnTheirsPending',
			$pendingTitles,
			'Keep someone else\'s pending AfC page'
		);
	}

	public function testUsernameFilter() {
		$userOne = static::getTestUser()->getUser();
		$userTwo = $this->getMutableTestUser()->getUser();
		$userThree = $this->getMutableTestUser()->getUser();

		$this->makeDraft( 'PageByUserOne', false, false, $userOne );
		$this->makeDraft( 'PageByUserTwo', false, false, $userTwo );
		$this->makeDraft( 'PageByUserThree', false, false, $userThree );

		$list = $this->getPageTriageList( [ 'username' => $userOne->getName() ] );
		$this->assertPages( [ 'PageByUserOne' ], $list, 'Single username' );

		$list = $this->getPageTriageList( [
			'username' => $userOne->getName() . '|' . $userTwo->getName(),
		] );
		$this->assertPages( [ 'PageByUserOne', 'PageByUserTwo' ], $list, 'Several usernames' );
	}

	public function testUsernameFilterLimit() {
		$usernames = [];
		for ( $i = 0; $i <= PageTriageUtil::MAX_USERNAME_FILTER; $i++ ) {
			$usernames[] = "Username filter test $i";
		}

		$this->expectApiErrorCode( 'toomanyvalues' );
		$this->getPageTriageList( [ 'username' => implode( '|', $usernames ) ] );
	}

	public function testFilterType() {
		$user = self::getTestUser()->getUser();
		$otherPage = $this->insertPage( 'PageOther', 'some content', 0, $user );
		$this->insertPage( 'PageDel', '[[Category:Articles_for_deletion]]', 0, $user );
		$this->insertPage( 'PageRedir', '#REDIRECT [[Foo]]', 0, $user );
		$this->insertPage( 'PageRfD', '[[Category:All_redirects_for_discussion]]', 0, $user );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
		] );
		$this->assertPages( [ 'PageOther', 'PageDel', 'PageRedir', 'PageRfD' ], $list,
			'All pages (no type filter)' );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'showothers' => 1,
		] );
		$this->assertPages( [ 'PageOther' ], $list,
			'Others only' );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'showdeleted' => 1,
		] );
		$this->assertPages( [ 'PageDel', 'PageRfD' ], $list,
			'Nominated for deletion only' );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'showdeleted' => 1,
			'showothers' => 1,
		] );
		$this->assertPages( [ 'PageOther', 'PageDel', 'PageRfD' ], $list,
			'Nominated for deletion and all others' );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'showredirs' => 1,
		] );
		$this->assertPages( [ 'PageRedir' ], $list,
			'Redirects only' );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'showredirs' => 1,
			'showothers' => 1,
		] );
		$this->assertPages( [ 'PageOther', 'PageRedir' ], $list,
			'Redirects and all others' );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'showdeleted' => 1,
			'showredirs' => 1,
		] );
		$this->assertPages( [ 'PageDel', 'PageRedir', 'PageRfD' ], $list,
			'Nominated for deletion and Redirects' );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'showdeleted' => 1,
			'showredirs' => 1,
			'showothers' => 1,
		] );
		$this->assertPages( [ 'PageOther', 'PageDel', 'PageRedir', 'PageRfD' ], $list,
			'Nominated for deletion, Redirects and all others => no filtering' );

		// Delete PageOther, then recreate it.
		$page = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $otherPage['title'] );

		$this->deletePage( $page, 'Test', $user );

		$this->insertPage( 'PageOther', 'some content', 0, $user );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'recreated' => 1,
		] );
		$this->assertPages( [ 'PageOther' ], $list,
			'Mainspace pages that were previously deleted' );
	}

	public function testUndelete() {
		$user = self::getTestUser()->getUser();
		$this->insertPage( 'PageNormal', 'some content', 0, $user );
		$this->insertPage( 'PageDelUndel', '[[Category:Articles_for_deletion]]', 0, $user );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
		] );
		$this->assertPages( [ 'PageNormal', 'PageDelUndel' ], $list,
			'All pages' );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'showdeleted' => 1,
		] );
		$this->assertPages( [ 'PageDelUndel' ], $list,
			'Nominated for deletion only' );

		// This edit is removing the 'nominated for deletion' category
		$this->editPage( 'PageDelUndel', 'Ok, it can stay' );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'showdeleted' => 1,
		] );
		$this->assertPages( [], $list,
			'Nothing is Nominated for deletion' );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'showothers' => 1,
		] );
		$this->assertPages( [ 'PageNormal', 'PageDelUndel' ], $list,
			'All pages are normal now' );

		// This edit nominates it for deletion again
		$this->editPage( 'PageDelUndel', '[[Category:Articles_for_deletion]]' );

		$list = $this->getPageTriageList( [
			'namespace' => 0,
			'showdeleted' => 1,
		] );
		$this->assertPages( [ 'PageDelUndel' ], $list,
			'Nominated for deletion only' );
	}

	/**
	 * The pagetriagelist API method should return a count of the pagetriage-tagged edits on an
	 * article's talk page.
	 */
	public function testTalkpageFeedbackCount() {
		// Create a test page.
		$testPageTitle = 'Article talkpage message test';
		$testPage = $this->insertPage( $testPageTitle, '' );

		// Check that it's in the queue and does not have any talk page message.
		$this->installMockHttp( $this->makeFakeHttpRequest( $this->getFakeOresScores() ) );
		$list = $this->doApiRequest( [ 'action' => 'pagetriagelist', 'page_id' => $testPage['id'] ] );
		$pageInfo = $list[0]['pagetriagelist']['pages'][0];
		$this->assertArrayHasKey( 'talkpage_feedback_count', $pageInfo );
		$this->assertSame( 0, $pageInfo['talkpage_feedback_count'] );

		// Add two messages to the talkpage. This is done via MessagePoster in the front end usually,
		// so we don't have a PageTriage PHP method to use here.
		$talkPageTitle = Title::makeTitle( NS_TALK, $testPageTitle );
		$page = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $talkPageTitle );
		$pageUpdater = $page->newPageUpdater( static::getTestSysop()->getUser() );
		$pageUpdater->setContent( SlotRecord::MAIN, new TextContent( 'Test message.' ) )
			->addTags( [ 'pagetriage' ] );
		$pageUpdater->saveRevision( CommentStoreComment::newUnsavedComment( 'edit summary' ), EDIT_NEW );

		$pageUpdater = $page->newPageUpdater( static::getTestSysop()->getUser() );
		$pageUpdater->setContent( SlotRecord::MAIN, new TextContent( 'Test message 2.' ) )
			->addTags( [ 'pagetriage' ] );
		$pageUpdater->saveRevision( CommentStoreComment::newUnsavedComment( 'edit summary' ), EDIT_UPDATE );

		// Retrieve the page's metadata again, and check that the talkpage feedback is flagged.
		$list = $this->doApiRequest( [ 'action' => 'pagetriagelist', 'page_id' => $testPage['id'] ] );
		$pageInfo = $list[0]['pagetriagelist']['pages'][0];
		$this->assertSame( 2, $pageInfo['talkpage_feedback_count'] );

		// Now the same, for a draft page
		$testDraftTitle = 'Draft talkpage message test';
		$testDraft = $this->insertPage( $testDraftTitle, '', $this->draftNsId );

		// Check that it's in the queue and does not have any talk page message.
		$list = $this->doApiRequest( [ 'action' => 'pagetriagelist', 'page_id' => $testDraft['id'] ] );
		$draftInfo = $list[0]['pagetriagelist']['pages'][0];
		$this->assertArrayHasKey( 'talkpage_feedback_count', $draftInfo );
		$this->assertSame( 0, $draftInfo['talkpage_feedback_count'] );

		// Add one message to the talkpage. This is done via MessagePoster in the front end usually,
		// so we don't have a PageTriage PHP method to use here.
		$draftTalkTitle = $testDraft['title']->getTalkPageIfDefined();
		$draft = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $draftTalkTitle );
		$pageUpdater = $draft->newPageUpdater( static::getTestSysop()->getUser() );
		$pageUpdater->setContent( SlotRecord::MAIN, new TextContent( 'Test message.' ) )
			->addTags( [ 'pagetriage' ] );
		$pageUpdater->saveRevision( CommentStoreComment::newUnsavedComment( 'edit summary' ), EDIT_NEW );

		// Retrieve the page's metadata again, and check that the talkpage feedback is flagged.
		$list = $this->doApiRequest( [ 'action' => 'pagetriagelist', 'page_id' => $testDraft['id'] ] );
		$draftInfo = $list[0]['pagetriagelist']['pages'][0];
		$this->assertSame( 1, $draftInfo['talkpage_feedback_count'] );
	}

	/**
	 * @covers \MediaWiki\Extension\PageTriage\ArticleCompile\ArticleCompileSnippet
	 */
	public function testDisambiguationPagesAreNotUnreferenced() {
		// Act like Extension:Disambiguator, which sets this page property for __DISAMBIG__.
		$this->setTemporaryHook( 'ContentAlterParserOutput', static function ( $content, $title, $parserOutput ) {
			if ( $content instanceof TextContent && str_contains( $content->getText(), '__DISAMBIG__' ) ) {
				$parserOutput->setUnsortedPageProperty( 'disambiguation', '' );
			}
		} );

		$this->makeMainspacePage( 'UnreferencedArticle', text: 'An article without citations.' );
		$this->makeMainspacePage( 'UnreferencedDisambiguation', text: "* [[Foo]]\n* [[Bar]]\n__DISAMBIG__" );
		$convertedId = $this->makeMainspacePage( 'ConvertedToDisambiguation', text: 'An article.' );
		$listParams = [ 'namespace' => NS_MAIN ];

		$this->assertPages(
			[ 'UnreferencedArticle', 'ConvertedToDisambiguation' ],
			$this->getPageTriageList( $listParams + [ 'unreferenced' => '1' ] ),
			'A disambiguation page is not listed as having no citations'
		);

		// Turn the article into a disambiguation page and compile its metadata again.
		$this->editPage( 'ConvertedToDisambiguation', "* [[Foo]]\n__DISAMBIG__" );
		ArticleCompileProcessor::newFromPageId( [ $convertedId ] )->compileMetadata();

		$this->assertPages(
			[ 'UnreferencedArticle' ],
			$this->getPageTriageList( $listParams + [ 'unreferenced' => '1' ] ),
			'An article turned into a disambiguation page is no longer listed as having no citations'
		);
	}

	/**
	 * @param array[] $pages pagetriagelist pages
	 * @return string[] Unprefixed titles
	 */
	private function pageTitlesFromList( array $pages ): array {
		return array_map( static function ( $item ) {
			$title = $item['title'];
			return strpos( $title, ':' ) !== false ?
				explode( ':', $title )[1] :
				$title;
		}, $pages );
	}

	/**
	 * The API must not disclose the name of a reviewer whose name is suppressed.
	 */
	public function testSuppressedReviewerIsNotDisclosed() {
		$reviewer = $this->getMutableTestUser()->getUser();
		$pageId = $this->makeDraft( __METHOD__ );

		// Record $reviewer as the last reviewer of the draft.
		$pageTriage = new PageTriage( $pageId );
		$pageTriage->setTriageStatus( QueueRecord::REVIEW_STATUS_REVIEWED, $reviewer );
		ArticleMetadata::clearStaticCache();

		// Before suppression the API shows the reviewer.
		$pageInfo = $this->getPageTriageList( [ 'page_id' => $pageId ] )[0];
		$this->assertSame( $reviewer->getName(), $pageInfo['reviewer'] );
		$this->assertFalse( $pageInfo['reviewer_hidden'] );
		$this->assertSame(
			'User:' . $reviewer->getName(),
			$pageInfo['reviewer_user_page']
		);

		// Suppress the name of the reviewer.
		$this->getServiceContainer()->getBlockUserFactory()->newBlockUser(
			$reviewer,
			$this->getTestUser( [ 'sysop', 'suppress' ] )->getAuthority(),
			'infinity',
			'test suppression',
			[ 'isHideUser' => true ]
		)->placeBlock();
		ArticleMetadata::clearStaticCache();

		// After suppression the API shows no reviewer data.
		$pageInfo = $this->getPageTriageList( [ 'page_id' => $pageId ] )[0];
		$this->assertNull( $pageInfo['reviewer'] );
		$this->assertTrue( $pageInfo['reviewer_hidden'] );
		$this->assertSame( '0', $pageInfo['ptrp_last_reviewed_by'] );

		$disclosingFields = [
			'reviewer_user_page',
			'reviewer_user_page_url',
			'reviewer_user_talk_page',
			'reviewer_user_talk_page_url',
			'reviewer_contribution_page',
			'reviewer_contribution_page_url',
		];
		foreach ( $disclosingFields as $field ) {
			$this->assertArrayNotHasKey( $field, $pageInfo );
		}

		// The name of the reviewer must not be anywhere in the response.
		$this->assertStringNotContainsString(
			$reviewer->getName(),
			json_encode( $pageInfo )
		);
	}
}
