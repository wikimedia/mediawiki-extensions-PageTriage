<?php

namespace MediaWiki\Extension\PageTriage\Test;

use MediaWiki\Extension\PageTriage\PageTriageUtil;
use MediaWiki\Notification\Notification;
use MediaWiki\Notification\NotificationService;
use MediaWiki\Notification\RecipientSet;
use MediaWiki\Notification\Types\WikiNotification;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentityValue;

/**
 * @covers \MediaWiki\Extension\PageTriage\PageTriageUtil
 * @group Database
 */
class PageTriageUtilTest extends PageTriageTestCase {

	public function testIsOresArticlequalityQuery() {
		$this->assertFalse( PageTriageUtil::isOresArticleQualityQuery( [ 'page_id' => '123' ] ) );
		$this->assertTrue(
			PageTriageUtil::isOresArticleQualityQuery( [ 'show_predicted_class_stub' => true ] )
		);
	}

	public function testIsOresDraftQualityQuery() {
		$this->assertFalse( PageTriageUtil::isOresDraftQualityQuery( [ 'page_id' => '123' ] ) );
		$this->assertTrue(
			PageTriageUtil::isOresDraftQualityQuery( [ 'show_predicted_issues_vandalism' => true ] )
		);
	}

	/**
	 * @dataProvider provideMapOresParamsToClassNames
	 */
	public function testMapOresParamsToClassNames( $model, $opts, $expect ) {
		$this->assertTrue( PageTriageUtil::mapOresParamsToClassNames( $model, $opts ) === $expect );
	}

	public static function provideMapOresParamsToClassNames() {
		$optsNoQualitySelected = [
			'showothers' => true,
			'showunreviewed' => true,
			'showdeleted' => true,
			'namespace' => 0,
		];

		$optsOneArticleQualitySelected = [
			'show_predicted_class_stub' => true,
			'showothers' => true,
			'showunreviewed' => true,
			'showdeleted' => true,
			'namespace' => 0,
		];

		$optsTwoArticleQualitySelected = [
			'show_predicted_class_stub' => true,
			'show_predicted_class_start' => true,
			'showothers' => true,
			'showunreviewed' => true,
			'showdeleted' => true,
			'namespace' => 0,
		];

		$optsOneDraftQualitySelected = [
			'show_predicted_issues_vandalism' => true,
			'showothers' => true,
			'showunreviewed' => true,
			'showdeleted' => true,
			'namespace' => 0,
		];

		$optsTwoDraftQualitySelected = [
			'show_predicted_issues_vandalism' => true,
			'show_predicted_issues_spam' => true,
			'showothers' => true,
			'showunreviewed' => true,
			'showdeleted' => true,
			'namespace' => 0,
		];

		$optsMixOfBothQualityTypes = [
			'show_predicted_class_stub' => true,
			'show_predicted_class_start' => true,
			'show_predicted_issues_vandalism' => true,
			'show_predicted_issues_spam' => true,
			'showothers' => true,
			'showunreviewed' => true,
			'showdeleted' => true,
			'namespace' => 0,
		];

		return [
			[ 'articlequality', $optsNoQualitySelected, [] ],
			[ 'articlequality', $optsOneArticleQualitySelected, [ 'Stub' ] ],
			[ 'articlequality', $optsTwoArticleQualitySelected, [ 'Stub', 'Start' ] ],
			[ 'draftquality', $optsNoQualitySelected, [] ],
			[ 'draftquality', $optsOneDraftQualitySelected, [ 'vandalism' ] ],
			[ 'draftquality', $optsTwoDraftQualitySelected, [ 'vandalism', 'spam' ] ],
			[ 'draftquality', $optsMixOfBothQualityTypes, [ 'vandalism', 'spam' ] ],
			[ 'draftquality', [], [] ],
		];
	}

	public function testCreateNotificationEvent() {
		$title = Title::makeTitle( NS_MAIN, 'NotificationTest' );
		$user = new UserIdentityValue( 1, 'NotificationTestUser' );
		$type = 'pagetriage-add-maintenance-tag';
		$extra = [
			'tags' => [ 'under review' ],
			'note' => '',
			'revId' => 163,
		];

		$notification = null;
		$notificationService = $this->createMock( NotificationService::class );
		$notificationService->expects( $this->once() )
			->method( 'notify' )
			->willReturnCallback( static function ( Notification $n, RecipientSet $r ) use ( &$notification ) {
				$notification = $n;
			} );
		$this->setService( 'NotificationService', $notificationService );

		PageTriageUtil::createNotificationEvent( $title, $user, $type, $extra );
		$this->assertInstanceOf( WikiNotification::class, $notification );

		$this->assertSame( 'NotificationTest', $notification->getTitle()->getDBkey() );
		$this->assertSame( $user, $notification->getAgent() );
		$this->assertSame( $type, $notification->getType() );
		$this->assertSame( $extra, $notification->getProperties() );
	}

	public function testGetUnreviewedDraftStats() {
		$unsubmittedDraft = $this->makeDraft( 'Unsubmitted draft', false, false, null, 'test' );
		$this->assertTrue( (bool)$unsubmittedDraft, 'Page successfully created (1)' );

		$submittedDraft1 = $this->makeDraft( 'Submitted draft 1', false, false, null,
			'[[Category:Pending AfC submissions]]' );
		$this->assertTrue( (bool)$submittedDraft1, 'Page successfully created (2)' );

		$submittedDraft2 = $this->makeDraft( 'Submitted draft 2', false, false, null,
			'[[Category:Pending AfC submissions]]' );
		$this->assertTrue( (bool)$submittedDraft2, 'Page successfully created (3)' );

		$declinedDraft = $this->makeDraft( 'Declined draft', false, false, null,
			'[[Category:Declined AfC submissions]]' );
		$this->assertTrue( (bool)$declinedDraft, 'Page successfully created (4)' );

		$stats = PageTriageUtil::getUnreviewedDraftStats();
		$this->assertSame(
			2,
			$stats[ 'count' ],
			'Number of unreviewed drafts is correct'
		);

		$revision = $this->getServiceContainer()->getRevisionLookup()
			->getRevisionByPageId( $submittedDraft1 );
		$timestamp = wfTimestamp( TS_ISO_8601, $revision->getTimestamp() );
		$this->assertSame(
			$timestamp,
			$stats[ 'oldest' ],
			'Timestamp of oldest unreviewed draft is correct'
		);
	}
}
