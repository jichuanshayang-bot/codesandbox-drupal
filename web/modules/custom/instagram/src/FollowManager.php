<?php

namespace Drupal\instagram;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Manages user-to-user follow relationships.
 */
class FollowManager {

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  public function __construct(Connection $database, TimeInterface $time) {
    $this->database = $database;
    $this->time = $time;
  }

  /**
   * Whether $follower follows $following.
   */
  public function isFollowing($follower_uid, $following_uid) {
    return (bool) $this->database->select('instagram_follow', 'f')
      ->condition('follower_uid', (int) $follower_uid)
      ->condition('following_uid', (int) $following_uid)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Start following. Returns FALSE on self-follow.
   */
  public function follow($follower_uid, $following_uid) {
    $follower_uid = (int) $follower_uid;
    $following_uid = (int) $following_uid;
    if ($follower_uid === $following_uid || $follower_uid === 0) {
      return FALSE;
    }
    if (!$this->isFollowing($follower_uid, $following_uid)) {
      $this->database->insert('instagram_follow')
        ->fields([
          'follower_uid' => $follower_uid,
          'following_uid' => $following_uid,
          'created' => $this->time->getRequestTime(),
        ])
        ->execute();
    }
    return TRUE;
  }

  /**
   * Stop following.
   */
  public function unfollow($follower_uid, $following_uid) {
    $this->database->delete('instagram_follow')
      ->condition('follower_uid', (int) $follower_uid)
      ->condition('following_uid', (int) $following_uid)
      ->execute();
  }

  /**
   * Toggle follow state. Returns the new state (TRUE = now following).
   */
  public function toggle($follower_uid, $following_uid) {
    if ($this->isFollowing($follower_uid, $following_uid)) {
      $this->unfollow($follower_uid, $following_uid);
      return FALSE;
    }
    return (bool) $this->follow($follower_uid, $following_uid);
  }

  /**
   * Number of followers of $uid.
   */
  public function followerCount($uid) {
    return (int) $this->database->select('instagram_follow', 'f')
      ->condition('following_uid', (int) $uid)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Number of users $uid follows.
   */
  public function followingCount($uid) {
    return (int) $this->database->select('instagram_follow', 'f')
      ->condition('follower_uid', (int) $uid)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * UIDs that $uid follows (newest first).
   *
   * @return int[]
   */
  public function getFollowingIds($uid) {
    $query = $this->database->select('instagram_follow', 'f')
      ->fields('f', ['following_uid'])
      ->condition('follower_uid', (int) $uid);
    $query->orderBy('f.created', 'DESC');
    return array_map('intval', $query->execute()->fetchCol());
  }

  /**
   * UIDs that follow $uid (newest first).
   *
   * @return int[]
   */
  public function getFollowerIds($uid) {
    $query = $this->database->select('instagram_follow', 'f')
      ->fields('f', ['follower_uid'])
      ->condition('following_uid', (int) $uid);
    $query->orderBy('f.created', 'DESC');
    return array_map('intval', $query->execute()->fetchCol());
  }

}
