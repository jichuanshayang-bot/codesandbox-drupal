<?php

namespace Drupal\instagram;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Manages per-user likes and saves (bookmarks) on posts.
 */
class EngagementManager {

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
   * Generic membership check.
   */
  protected function has($table, $uid, $nid) {
    return (bool) $this->database->select($table, 't')
      ->condition('uid', (int) $uid)
      ->condition('nid', (int) $nid)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Generic toggle. Returns the new state (TRUE = now a member).
   */
  protected function toggle($table, $uid, $nid) {
    $uid = (int) $uid;
    $nid = (int) $nid;
    if ($uid === 0) {
      return FALSE;
    }
    if ($this->has($table, $uid, $nid)) {
      $this->database->delete($table)
        ->condition('uid', $uid)
        ->condition('nid', $nid)
        ->execute();
      return FALSE;
    }
    $this->database->insert($table)
      ->fields(['uid' => $uid, 'nid' => $nid, 'created' => $this->time->getRequestTime()])
      ->execute();
    return TRUE;
  }

  /* ----- Likes ----- */

  public function toggleLike($uid, $nid) {
    return $this->toggle('instagram_like', $uid, $nid);
  }

  public function isLiked($uid, $nid) {
    return $this->has('instagram_like', $uid, $nid);
  }

  public function likeCount($nid) {
    return (int) $this->database->select('instagram_like', 't')
      ->condition('nid', (int) $nid)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * UIDs who liked a post (newest first).
   *
   * @return int[]
   */
  public function getLikerIds($nid) {
    $query = $this->database->select('instagram_like', 't')
      ->fields('t', ['uid'])
      ->condition('nid', (int) $nid);
    $query->orderBy('t.created', 'DESC');
    return array_map('intval', $query->execute()->fetchCol());
  }

  /* ----- Saves ----- */

  public function toggleSave($uid, $nid) {
    return $this->toggle('instagram_save', $uid, $nid);
  }

  public function isSaved($uid, $nid) {
    return $this->has('instagram_save', $uid, $nid);
  }

  /**
   * Node IDs a user saved (newest first).
   *
   * @return int[]
   */
  public function getSavedNids($uid) {
    $query = $this->database->select('instagram_save', 't')
      ->fields('t', ['nid'])
      ->condition('uid', (int) $uid);
    $query->orderBy('t.created', 'DESC');
    return array_map('intval', $query->execute()->fetchCol());
  }

}
