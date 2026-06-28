<?php

namespace Drupal\instagram\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\Component\Utility\Html;
use Drupal\Core\Render\Markup;
use Drupal\instagram\EngagementManager;
use Drupal\instagram\FollowManager;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Renders the Instagram feed, profiles, likes and follows.
 */
class InstagramController extends ControllerBase {

  /**
   * The date formatter.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  /**
   * The follow manager.
   *
   * @var \Drupal\instagram\FollowManager
   */
  protected $followManager;

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountInterface
   */
  protected $currentUser;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected $requestStack;

  /**
   * The engagement (likes / saves) manager.
   *
   * @var \Drupal\instagram\EngagementManager
   */
  protected $engagement;

  public function __construct(EntityTypeManagerInterface $entity_type_manager, DateFormatterInterface $date_formatter, FollowManager $follow_manager, AccountInterface $current_user, RequestStack $request_stack, EngagementManager $engagement) {
    $this->entityTypeManager = $entity_type_manager;
    $this->dateFormatter = $date_formatter;
    $this->followManager = $follow_manager;
    $this->currentUser = $current_user;
    $this->requestStack = $request_stack;
    $this->engagement = $engagement;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('date.formatter'),
      $container->get('instagram.follow'),
      $container->get('current_user'),
      $container->get('request_stack'),
      $container->get('instagram.engagement')
    );
  }

  /**
   * Build the bottom navigation bar data shared across pages.
   */
  protected function navData() {
    $uid = (int) $this->currentUser->id();
    $profile_url = $uid > 0
      ? Url::fromRoute('instagram.profile', ['user' => $uid])->toString()
      : Url::fromRoute('instagram.feed')->toString();
    return [
      'home' => Url::fromRoute('instagram.feed')->toString(),
      'search' => Url::fromRoute('instagram.search')->toString(),
      'explore' => Url::fromRoute('instagram.explore')->toString(),
      'notifications' => $uid > 0 ? Url::fromRoute('instagram.notifications')->toString() : '',
      'saved' => $uid > 0 ? Url::fromRoute('instagram.saved')->toString() : '',
      'profile' => $profile_url,
      'authenticated' => $uid > 0,
    ];
  }

  /**
   * Build a generic "post grid" page (explore / saved / hashtag).
   */
  protected function buildGridPage($title, array $nids, $empty_message, $back_url = NULL) {
    $storage = $this->entityTypeManager->getStorage('node');
    $posts = [];
    if ($nids) {
      $nodes = $storage->loadMultiple($nids);
      foreach ($nids as $nid) {
        if (isset($nodes[$nid]) && $nodes[$nid]->isPublished()) {
          $posts[] = $this->buildPostData($nodes[$nid]);
        }
      }
    }
    return [
      '#theme' => 'instagram_grid',
      '#title' => $title,
      '#posts' => $posts,
      '#empty_message' => $empty_message,
      '#back_url' => $back_url ?: Url::fromRoute('instagram.feed')->toString(),
      '#nav' => $this->navData(),
      '#attached' => ['library' => ['instagram/feed']],
      '#cache' => [
        'tags' => ['node_list:instagram_post'],
        'contexts' => ['user'],
      ],
    ];
  }

  /**
   * Explore: every post, newest first.
   */
  public function explore() {
    $nids = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'instagram_post')
      ->condition('status', 1)
      ->sort('created', 'DESC')
      ->range(0, 60)
      ->execute();
    return $this->buildGridPage('発見', array_values($nids), 'まだ投稿がありません。');
  }

  /**
   * Saved: posts the current user bookmarked.
   */
  public function saved() {
    $nids = $this->engagement->getSavedNids($this->currentUser->id());
    return $this->buildGridPage('保存済み', $nids, '保存した投稿はまだありません。投稿の🔖ボタンで保存できます。');
  }

  /**
   * Title callback for the hashtag page.
   */
  public function tagTitle($tag) {
    return '#' . $tag;
  }

  /**
   * Hashtag page: posts whose caption contains #tag.
   */
  public function tag($tag) {
    $nids = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'instagram_post')
      ->condition('status', 1)
      ->condition('field_caption', '#' . $tag, 'CONTAINS')
      ->sort('created', 'DESC')
      ->range(0, 60)
      ->execute();
    return $this->buildGridPage('#' . $tag, array_values($nids), 'このタグの投稿はまだありません。');
  }

  /**
   * List the users who liked a post (reuses the user-list theme).
   */
  public function likers(NodeInterface $node) {
    $rows = [];
    if ($node->bundle() === 'instagram_post') {
      $ids = $this->engagement->getLikerIds($node->id());
      if ($ids) {
        $users = $this->entityTypeManager->getStorage('user')->loadMultiple($ids);
        foreach ($ids as $id) {
          if (isset($users[$id]) && $users[$id]->isActive()) {
            $rows[] = $this->buildUserRow($users[$id]);
          }
        }
      }
    }
    return [
      '#theme' => 'instagram_user_list',
      '#title' => 'いいね',
      '#owner_name' => $node->label(),
      '#rows' => $rows,
      '#empty_message' => 'まだいいねがありません。',
      '#back_url' => $node->toUrl()->toString(),
      '#attached' => ['library' => ['instagram/feed']],
      '#cache' => ['tags' => $node->getCacheTags(), 'contexts' => ['user']],
    ];
  }

  /**
   * Notifications: likes, comments on your posts and new followers.
   */
  public function notifications() {
    $uid = (int) $this->currentUser->id();
    $database = \Drupal::database();

    // The current user's post node IDs.
    $my_nids = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'instagram_post')
      ->condition('uid', $uid)
      ->execute();

    $events = [];

    // Likes on my posts (by others).
    if ($my_nids) {
      $rows = $database->select('instagram_like', 'l')
        ->fields('l', ['uid', 'nid', 'created'])
        ->condition('nid', $my_nids, 'IN')
        ->condition('uid', $uid, '<>')
        ->orderBy('created', 'DESC')
        ->range(0, 30)
        ->execute();
      foreach ($rows as $row) {
        $events[] = ['type' => 'like', 'actor' => (int) $row->uid, 'nid' => (int) $row->nid, 'created' => (int) $row->created];
      }

      // Comments on my posts (by others).
      if ($database->schema()->tableExists('comment_field_data')) {
        $rows = $database->select('comment_field_data', 'c')
          ->fields('c', ['uid', 'entity_id', 'created'])
          ->condition('entity_type', 'node')
          ->condition('field_name', 'comment')
          ->condition('entity_id', $my_nids, 'IN')
          ->condition('uid', $uid, '<>')
          ->orderBy('created', 'DESC')
          ->range(0, 30)
          ->execute();
        foreach ($rows as $row) {
          $events[] = ['type' => 'comment', 'actor' => (int) $row->uid, 'nid' => (int) $row->entity_id, 'created' => (int) $row->created];
        }
      }
    }

    // New followers.
    $rows = $database->select('instagram_follow', 'f')
      ->fields('f', ['follower_uid', 'created'])
      ->condition('following_uid', $uid)
      ->orderBy('created', 'DESC')
      ->range(0, 30)
      ->execute();
    foreach ($rows as $row) {
      $events[] = ['type' => 'follow', 'actor' => (int) $row->follower_uid, 'nid' => 0, 'created' => (int) $row->created];
    }

    // Sort all events by time, newest first.
    usort($events, fn($a, $b) => $b['created'] <=> $a['created']);
    $events = array_slice($events, 0, 40);

    $messages = ['like' => 'があなたの投稿にいいねしました', 'comment' => 'があなたの投稿にコメントしました', 'follow' => 'があなたをフォローしました'];
    $user_storage = $this->entityTypeManager->getStorage('user');
    $items = [];
    foreach ($events as $event) {
      $actor = $user_storage->load($event['actor']);
      if (!$actor) {
        continue;
      }
      $name = $this->profileName($actor);
      $items[] = [
        'actor' => $name,
        'initial' => mb_strtoupper(mb_substr($name, 0, 1)),
        'avatar_url' => $this->avatarUrl($actor),
        'actor_url' => Url::fromRoute('instagram.profile', ['user' => $event['actor']])->toString(),
        'message' => $messages[$event['type']],
        'target_url' => $event['nid']
          ? Url::fromRoute('entity.node.canonical', ['node' => $event['nid']])->toString()
          : Url::fromRoute('instagram.profile', ['user' => $event['actor']])->toString(),
        'time' => $this->dateFormatter->format($event['created'], 'custom', 'Y/m/d H:i'),
        'icon' => $event['type'] === 'like' ? '❤️' : ($event['type'] === 'comment' ? '💬' : '👤'),
      ];
    }

    return [
      '#theme' => 'instagram_notifications',
      '#items' => $items,
      '#back_url' => Url::fromRoute('instagram.feed')->toString(),
      '#nav' => $this->navData(),
      '#attached' => ['library' => ['instagram/feed']],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Build the feed page (all posts or only followed users).
   */
  public function feed() {
    $view = $this->requestStack->getCurrentRequest()->query->get('view') === 'following'
      ? 'following'
      : 'all';

    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->condition('type', 'instagram_post')
      ->condition('status', 1)
      ->sort('created', 'DESC')
      ->accessCheck(TRUE)
      ->range(0, 50);

    $empty_message = 'まだ投稿がありません。';
    if ($view === 'following') {
      $following = $this->currentUser->isAuthenticated()
        ? $this->followManager->getFollowingIds($this->currentUser->id())
        : [];
      if (empty($following)) {
        // No follows: return no posts but keep the tab usable.
        $query->condition('uid', 0);
        $empty_message = $this->currentUser->isAuthenticated()
          ? 'フォロー中のユーザーがいません。気になるユーザーをフォローしましょう。'
          : 'フォロー中のフィードを見るにはログインしてください。';
      }
      else {
        $query->condition('uid', $following, 'IN');
      }
    }

    $ids = $query->execute();
    $nodes = $ids ? $storage->loadMultiple($ids) : [];
    $posts = [];
    foreach ($nodes as $node) {
      $posts[] = $this->buildPostData($node);
    }

    return [
      '#theme' => 'instagram_feed',
      '#posts' => $posts,
      '#active_view' => $view,
      '#empty_message' => $empty_message,
      '#all_url' => Url::fromRoute('instagram.feed')->toString(),
      '#following_url' => Url::fromRoute('instagram.feed', [], ['query' => ['view' => 'following']])->toString(),
      '#search_url' => Url::fromRoute('instagram.search')->toString(),
      '#add_url' => Url::fromUri('internal:/node/add/instagram_post')->toString(),
      '#nav' => $this->navData(),
      '#attached' => ['library' => ['instagram/feed']],
      '#cache' => [
        'tags' => ['node_list:instagram_post'],
        'contexts' => ['user', 'url.query_args:view'],
      ],
    ];
  }

  /**
   * Title callback for the profile page.
   */
  public function profileTitle(UserInterface $user) {
    return $this->profileName($user);
  }

  /**
   * Resolve the display name: custom field, falling back to the account name.
   */
  protected function profileName(UserInterface $user) {
    if ($user->hasField('field_display_name')) {
      $custom = trim((string) $user->get('field_display_name')->value);
      if ($custom !== '') {
        return $custom;
      }
    }
    return $user->getDisplayName();
  }

  /**
   * Resolve the avatar image URL, or '' if none set.
   */
  protected function avatarUrl(UserInterface $user) {
    if ($user->hasField('field_avatar') && !$user->get('field_avatar')->isEmpty()) {
      $file = $user->get('field_avatar')->entity;
      if ($file) {
        return \Drupal::service('file_url_generator')->generateString($file->getFileUri());
      }
    }
    return '';
  }

  /**
   * A user's profile page: their posts plus follow stats.
   */
  public function profile(UserInterface $user) {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->condition('type', 'instagram_post')
      ->condition('status', 1)
      ->condition('uid', $user->id())
      ->sort('created', 'DESC')
      ->accessCheck(TRUE)
      ->execute();
    $nodes = $ids ? $storage->loadMultiple($ids) : [];

    $posts = [];
    foreach ($nodes as $node) {
      $posts[] = $this->buildPostData($node);
    }

    $name = $this->profileName($user);
    $is_self = (int) $this->currentUser->id() === (int) $user->id();

    return [
      '#theme' => 'instagram_profile',
      '#name' => $name,
      '#initial' => mb_strtoupper(mb_substr($name, 0, 1)),
      '#avatar_url' => $this->avatarUrl($user),
      '#bio' => $user->hasField('field_bio') ? ($user->get('field_bio')->value ?? '') : '',
      '#website' => $user->hasField('field_website') ? ($user->get('field_website')->value ?? '') : '',
      '#highlights' => $this->buildHighlightBubbles($user->id()),
      '#add_highlight_url' => Url::fromUri('internal:/node/add/instagram_highlight')->toString(),
      '#settings_url' => Url::fromRoute('instagram.settings')->toString(),
      '#posts' => $posts,
      '#post_count' => count($posts),
      '#follower_count' => $this->followManager->followerCount($user->id()),
      '#following_count' => $this->followManager->followingCount($user->id()),
      '#followers_url' => Url::fromRoute('instagram.followers', ['user' => $user->id()])->toString(),
      '#following_list_url' => Url::fromRoute('instagram.following', ['user' => $user->id()])->toString(),
      '#is_self' => $is_self,
      '#can_follow' => !$is_self && $this->currentUser->isAuthenticated(),
      '#is_following' => $this->currentUser->isAuthenticated() && $this->followManager->isFollowing($this->currentUser->id(), $user->id()),
      '#follow_url' => Url::fromRoute('instagram.follow_toggle', ['user' => $user->id()])->toString(),
      '#feed_url' => Url::fromRoute('instagram.feed')->toString(),
      '#nav' => $this->navData(),
      '#attached' => ['library' => ['instagram/feed']],
      '#cache' => [
        'tags' => ['node_list:instagram_post', 'user:' . $user->id()],
        'contexts' => ['user'],
      ],
    ];
  }

  /**
   * Search users (name) and posts (caption / hashtag).
   */
  public function search() {
    $q = trim((string) $this->requestStack->getCurrentRequest()->query->get('q', ''));

    $users = [];
    $posts = [];

    if ($q !== '') {
      // Users: match account name or display name.
      $user_storage = $this->entityTypeManager->getStorage('user');
      $uq = $user_storage->getQuery()->accessCheck(TRUE);
      $term = ltrim($q, '@#');
      $group = $uq->orConditionGroup()
        ->condition('name', $term, 'CONTAINS')
        ->condition('field_display_name', $term, 'CONTAINS');
      $uids = $uq->condition($group)
        ->condition('status', 1)
        ->condition('uid', 0, '>')
        ->sort('name', 'ASC')
        ->range(0, 20)
        ->execute();
      if ($uids) {
        foreach ($user_storage->loadMultiple($uids) as $user) {
          $users[] = $this->buildUserRow($user);
        }
      }

      // Posts: match caption (hashtags are part of the caption text).
      $node_storage = $this->entityTypeManager->getStorage('node');
      $nids = $node_storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', 'instagram_post')
        ->condition('status', 1)
        ->condition('field_caption', $q, 'CONTAINS')
        ->sort('created', 'DESC')
        ->range(0, 30)
        ->execute();
      if ($nids) {
        foreach ($node_storage->loadMultiple($nids) as $node) {
          $posts[] = $this->buildPostData($node);
        }
      }
    }

    return [
      '#theme' => 'instagram_search',
      '#q' => $q,
      '#users' => $users,
      '#posts' => $posts,
      '#action_url' => Url::fromRoute('instagram.search')->toString(),
      '#feed_url' => Url::fromRoute('instagram.feed')->toString(),
      '#nav' => $this->navData(),
      '#attached' => ['library' => ['instagram/feed']],
      '#cache' => [
        'tags' => ['node_list:instagram_post', 'user_list'],
        'contexts' => ['user', 'url.query_args:q'],
      ],
    ];
  }

  /**
   * Title callback for the follower / following list.
   */
  public function followListTitle(UserInterface $user, $mode) {
    return $mode === 'followers' ? 'フォロワー' : 'フォロー中';
  }

  /**
   * Render a list of followers or followed users.
   */
  public function followList(UserInterface $user, $mode) {
    $ids = $mode === 'followers'
      ? $this->followManager->getFollowerIds($user->id())
      : $this->followManager->getFollowingIds($user->id());

    $rows = [];
    if ($ids) {
      $users = $this->entityTypeManager->getStorage('user')->loadMultiple($ids);
      // Preserve the ordering returned by the follow manager.
      foreach ($ids as $id) {
        if (isset($users[$id]) && $users[$id]->isActive()) {
          $rows[] = $this->buildUserRow($users[$id]);
        }
      }
    }

    $empty = $mode === 'followers'
      ? 'まだフォロワーがいません。'
      : 'まだ誰もフォローしていません。';

    return [
      '#theme' => 'instagram_user_list',
      '#title' => $mode === 'followers' ? 'フォロワー' : 'フォロー中',
      '#owner_name' => $this->profileName($user),
      '#rows' => $rows,
      '#empty_message' => $empty,
      '#back_url' => Url::fromRoute('instagram.profile', ['user' => $user->id()])->toString(),
      '#attached' => ['library' => ['instagram/feed']],
      '#cache' => [
        'tags' => ['user_list', 'user:' . $user->id()],
        'contexts' => ['user'],
      ],
    ];
  }

  /**
   * Title callback for the highlight viewer.
   */
  public function highlightTitle(NodeInterface $node) {
    return $node->label();
  }

  /**
   * Story-style highlight viewer.
   */
  public function highlight(NodeInterface $node) {
    if ($node->bundle() !== 'instagram_highlight') {
      throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
    }

    $slides = [];
    if ($node->hasField('field_posts')) {
      foreach ($node->get('field_posts')->referencedEntities() as $post) {
        if ($post instanceof NodeInterface && $post->bundle() === 'instagram_post' && $post->isPublished()) {
          $data = $this->buildPostData($post);
          $slides[] = [
            'image_url' => $data['image_url'],
            'alt' => $data['alt'],
            'caption' => $data['caption'],
            'author' => $data['author'],
            'url' => $data['url'],
          ];
        }
      }
    }

    $owner = $node->getOwner();
    $back_url = $owner && $owner->id()
      ? Url::fromRoute('instagram.profile', ['user' => $owner->id()])->toString()
      : Url::fromRoute('instagram.feed')->toString();

    return [
      '#theme' => 'instagram_highlight',
      '#title' => $node->label(),
      '#slides' => $slides,
      '#back_url' => $back_url,
      '#attached' => ['library' => ['instagram/feed']],
      '#cache' => [
        'tags' => $node->getCacheTags(),
        'contexts' => ['user'],
      ],
    ];
  }

  /**
   * Toggle the current user's like on a post (AJAX endpoint).
   */
  public function like(NodeInterface $node) {
    if ($node->bundle() !== 'instagram_post') {
      return new JsonResponse(['error' => 'invalid'], 400);
    }
    if (!$this->currentUser->isAuthenticated()) {
      return new JsonResponse(['error' => 'login_required'], 403);
    }
    $liked = $this->engagement->toggleLike($this->currentUser->id(), $node->id());
    return new JsonResponse([
      'liked' => $liked,
      'likes' => $this->engagement->likeCount($node->id()),
    ]);
  }

  /**
   * Toggle the current user's save (bookmark) on a post (AJAX endpoint).
   */
  public function saveToggle(NodeInterface $node) {
    if ($node->bundle() !== 'instagram_post') {
      return new JsonResponse(['error' => 'invalid'], 400);
    }
    $saved = $this->engagement->toggleSave($this->currentUser->id(), $node->id());
    return new JsonResponse(['saved' => $saved]);
  }

  /**
   * Toggle following a user (AJAX endpoint).
   */
  public function followToggle(UserInterface $user) {
    if ((int) $user->id() === (int) $this->currentUser->id()) {
      return new JsonResponse(['error' => 'self'], 400);
    }
    $following = $this->followManager->toggle($this->currentUser->id(), $user->id());
    return new JsonResponse([
      'following' => $following,
      'follower_count' => $this->followManager->followerCount($user->id()),
    ]);
  }

  /**
   * Escape a caption and turn #hashtags into links. Returns safe markup.
   */
  protected function linkifyHashtags($caption) {
    if ($caption === '' || $caption === NULL) {
      return Markup::create('');
    }
    $escaped = Html::escape($caption);
    // Match hashtags containing letters / numbers / underscore (incl. Japanese).
    $linked = preg_replace_callback('/#([0-9A-Za-z_\x{3000}-\x{9fff}\x{ff00}-\x{ffef}]+)/u', function ($m) {
      $url = Url::fromRoute('instagram.tag', ['tag' => $m[1]])->toString();
      return '<a class="ig-tag-link" href="' . $url . '">#' . $m[1] . '</a>';
    }, $escaped);
    return Markup::create($linked);
  }

  /**
   * Build a render-friendly row for one user (used in follow lists).
   */
  protected function buildUserRow(UserInterface $user) {
    $uid = (int) $user->id();
    $current_id = (int) $this->currentUser->id();
    $name = $this->profileName($user);
    $can_follow = $this->currentUser->isAuthenticated() && $uid !== $current_id;

    return [
      'uid' => $uid,
      'name' => $name,
      'initial' => mb_strtoupper(mb_substr($name, 0, 1)),
      'avatar_url' => $this->avatarUrl($user),
      'profile_url' => Url::fromRoute('instagram.profile', ['user' => $uid])->toString(),
      'can_follow' => $can_follow,
      'is_following' => $can_follow && $this->followManager->isFollowing($current_id, $uid),
      'follow_url' => Url::fromRoute('instagram.follow_toggle', ['user' => $uid])->toString(),
    ];
  }

  /**
   * Build the circular highlight bubbles for a user's profile.
   */
  protected function buildHighlightBubbles($uid) {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->condition('type', 'instagram_highlight')
      ->condition('status', 1)
      ->condition('uid', $uid)
      ->sort('created', 'DESC')
      ->accessCheck(TRUE)
      ->execute();
    if (!$ids) {
      return [];
    }

    $generator = \Drupal::service('file_url_generator');
    $bubbles = [];
    foreach ($storage->loadMultiple($ids) as $highlight) {
      // Cover: prefer field_cover, fall back to first referenced post image.
      $cover = '';
      if ($highlight->hasField('field_cover') && !$highlight->get('field_cover')->isEmpty()) {
        $file = $highlight->get('field_cover')->entity;
        if ($file) {
          $cover = $generator->generateString($file->getFileUri());
        }
      }
      if (!$cover && $highlight->hasField('field_posts')) {
        foreach ($highlight->get('field_posts')->referencedEntities() as $post) {
          if ($post->hasField('field_image') && !$post->get('field_image')->isEmpty()) {
            $file = $post->get('field_image')->entity;
            if ($file) {
              $cover = $generator->generateString($file->getFileUri());
              break;
            }
          }
        }
      }

      $bubbles[] = [
        'title' => $highlight->label(),
        'cover_url' => $cover,
        'url' => Url::fromRoute('instagram.highlight', ['node' => $highlight->id()])->toString(),
      ];
    }
    return $bubbles;
  }

  /**
   * Build a render-friendly data array for one post.
   */
  protected function buildPostData(NodeInterface $node) {
    $author = $node->getOwner();
    $author_id = $author ? (int) $author->id() : 0;
    $name = $author && $author->id() ? $this->profileName($author) : '匿名';
    $author_avatar = $author && $author->id() ? $this->avatarUrl($author) : '';

    // Image URL.
    $image_url = '';
    $alt = '';
    if (!$node->get('field_image')->isEmpty()) {
      $item = $node->get('field_image')->first();
      $file = $item->entity;
      if ($file) {
        $image_url = \Drupal::service('file_url_generator')->generateString($file->getFileUri());
        $alt = $item->alt;
      }
    }

    $caption = $node->get('field_caption')->value ?? '';
    $current_uid = (int) $this->currentUser->id();
    $likes = $this->engagement->likeCount($node->id());
    $liked = $current_uid > 0 && $this->engagement->isLiked($current_uid, $node->id());
    $saved = $current_uid > 0 && $this->engagement->isSaved($current_uid, $node->id());

    $comment_count = 0;
    if ($node->hasField('comment') && !$node->get('comment')->isEmpty()) {
      $comment_count = (int) $node->get('comment')->comment_count;
    }

    // Follow state for the post author.
    $current_id = (int) $this->currentUser->id();
    $can_follow = $this->currentUser->isAuthenticated() && $author_id && $author_id !== $current_id;
    $is_following = $can_follow && $this->followManager->isFollowing($current_id, $author_id);

    return [
      'nid' => $node->id(),
      'author' => $name,
      'author_id' => $author_id,
      'author_url' => $author_id ? Url::fromRoute('instagram.profile', ['user' => $author_id])->toString() : '',
      'avatar_url' => $author_avatar,
      'initial' => mb_strtoupper(mb_substr($name, 0, 1)),
      'image_url' => $image_url,
      'alt' => $alt,
      'caption' => $caption,
      'caption_html' => $this->linkifyHashtags($caption),
      'likes' => $likes,
      'liked' => $liked,
      'saved' => $saved,
      'comment_count' => $comment_count,
      'created' => $this->dateFormatter->format($node->getCreatedTime(), 'custom', 'Y/m/d H:i'),
      'url' => $node->toUrl()->toString(),
      'like_url' => Url::fromRoute('instagram.like', ['node' => $node->id()])->toString(),
      'save_url' => Url::fromRoute('instagram.save_toggle', ['node' => $node->id()])->toString(),
      'likers_url' => Url::fromRoute('instagram.likers', ['node' => $node->id()])->toString(),
      'can_follow' => $can_follow,
      'is_following' => $is_following,
      'follow_url' => $author_id ? Url::fromRoute('instagram.follow_toggle', ['user' => $author_id])->toString() : '',
    ];
  }

}
