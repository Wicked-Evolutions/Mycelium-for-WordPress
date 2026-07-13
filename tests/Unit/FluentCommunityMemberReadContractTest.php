<?php
/**
 * Issue #61 — runtime capability contract for the member course read slice.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

namespace FluentCommunity\Modules\Course\Model {
	final class Course {
		public static function where( $field, $value ) {
			return new \MyceliumCourseContractCourseQuery();
		}
	}

	final class CourseLesson {
		public static function where( $field, $value ) {
			return new \MyceliumCourseContractLessonQuery();
		}
	}
}

namespace FluentCommunity\App\Models {
	final class Reaction {
		public static function where( $field, $value ) {
			return ( new \MyceliumCourseContractReactionQuery() )->where( $field, $value );
		}
	}
}

namespace {

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class MyceliumCourseContractCourseQuery {
	public function find( $id ) {
		return (object) array( 'id' => (int) $id, 'privacy' => 'public' );
	}
}

final class MyceliumCourseContractLessonQuery {
	public function where( $field, $value ) {
		return $this;
	}

	public function pluck( $field ) {
		return $this;
	}

	public function toArray() {
		return array( 101, 102, 103, 104 );
	}
}

final class MyceliumCourseContractReactionQuery {
	public function where( $field, $value ) {
		return $this;
	}

	public function whereIn( $field, $values ) {
		return $this;
	}

	public function count() {
		return 2;
	}
}

final class FluentCommunityMemberReadContractTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_only_the_member_course_slice_uses_basic_authenticated_read_capability(): void {
		$GLOBALS['_wp_registered_abilities']  = array();
		$GLOBALS['_wp_test_action_callbacks'] = array();
		$GLOBALS['_test_current_user_id']     = 10;
		$GLOBALS['_test_user_caps']           = array( 'read' );
		ini_set( 'error_log', '/dev/null' );

		$root = dirname( __DIR__, 2 ) . '/';
		require_once $root . 'includes/abilities/fluent/_shared/security.php';
		require_once $root . 'includes/abilities/fluent/_shared/helpers.php';
		require_once $root . 'includes/abilities/fluent/_shared/schemas.php';
		require_once $root . 'includes/compat.php';
		require_once $root . 'includes/abilities/fluent/includes/community/abilities.php';
		require_once $root . 'includes/abilities/fluent/includes/community/abilities-v2.php';
		do_action( 'wp_abilities_api_init' );

		$member_reads = array(
			'fluent-community/list-courses',
			'fluent-community/get-course',
			'fluent-community/get-course-by-slug',
			'fluent-community/list-lessons',
			'fluent-community/get-lesson',
			'fluent-community/get-course-progress',
			'fluent-community/get-course-enrollment',
		);
		foreach ( $member_reads as $slug ) {
			$ability = wp_get_ability( $slug );
			$this->assertNotNull( $ability, $slug );
			$this->assertTrue( $ability->check_permissions( array() ), $slug );
		}

		$this->assertFalse(
			wp_get_ability( 'fluent-community/get-profile' )->check_permissions( array() ),
			'Unrelated community reads must not be widened by the member course slice.'
		);

		$progress_args   = $GLOBALS['_wp_registered_abilities']['fluent-community/get-course-progress'];
		$progress_result = wp_get_ability( 'fluent-community/get-course-progress' )->execute( array( 'course_id' => 7 ) );
		$this->assertSame( array(
			'course_id'     => 7,
			'user_id'       => 10,
			'total_lessons' => 4,
			'completed'     => 2,
			'percentage'    => 50.0,
			'is_complete'   => false,
		), $progress_result );
		$this->assertSame(
			array_keys( $progress_result ),
			array_keys( $progress_args['output_schema']['properties'] ),
			'The registered output contract must describe the callback DTO exactly.'
		);
	}
}
}
