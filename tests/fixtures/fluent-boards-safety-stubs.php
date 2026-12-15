<?php

namespace FluentBoards\App\Services;

final class PermissionManager {
	public static array $calls = array();
	public static bool $membership = true;
	public static bool $may_write = true;

	public static function isAdmin( int $user, bool $use_cache ): bool {
		self::$calls[] = array( 'admin', $user, $use_cache );
		return false;
	}

	public static function isFluentBoardsUser( int $user ): bool {
		self::$calls[] = array( 'membership', $user );
		return self::$membership;
	}

	public static function userHasBoardPermission( int $board, string $method, int $user ): bool {
		self::$calls[] = array( 'board', $board, $method, $user );
		return self::$may_write;
	}
}
