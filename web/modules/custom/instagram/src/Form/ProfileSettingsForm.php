<?php

namespace Drupal\instagram\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Instagram-style profile settings form (avatar, name, bio, website).
 */
class ProfileSettingsForm extends FormBase {

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountInterface
   */
  protected $currentUser;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  public function __construct(AccountInterface $current_user, EntityTypeManagerInterface $entity_type_manager) {
    $this->currentUser = $current_user;
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('current_user'),
      $container->get('entity_type.manager')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'instagram_profile_settings';
  }

  /**
   * Load the full user entity for the current account.
   */
  protected function loadUser() {
    return $this->entityTypeManager->getStorage('user')->load($this->currentUser->id());
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $user = $this->loadUser();

    $default_avatar = [];
    if ($user->hasField('field_avatar') && !$user->get('field_avatar')->isEmpty()) {
      $default_avatar = [$user->get('field_avatar')->target_id];
    }

    $form['field_avatar'] = [
      '#type' => 'managed_file',
      '#title' => $this->t('プロフィール写真'),
      '#upload_location' => 'public://instagram/avatars',
      '#default_value' => $default_avatar,
      '#upload_validators' => [
        'file_validate_extensions' => ['png jpg jpeg gif'],
        'file_validate_size' => [5 * 1024 * 1024],
      ],
      '#description' => $this->t('PNG / JPG / GIF（5MBまで）'),
    ];

    $form['field_display_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('表示名'),
      '#default_value' => $user->get('field_display_name')->value ?? '',
      '#maxlength' => 60,
      '#description' => $this->t('空欄の場合はユーザー名（@name）が使われます。', ['@name' => $user->getAccountName()]),
    ];

    $form['field_bio'] = [
      '#type' => 'textarea',
      '#title' => $this->t('自己紹介'),
      '#default_value' => $user->get('field_bio')->value ?? '',
      '#rows' => 3,
      '#maxlength' => 300,
    ];

    $form['field_website'] = [
      '#type' => 'textfield',
      '#title' => $this->t('ウェブサイト'),
      '#default_value' => $user->get('field_website')->value ?? '',
      '#maxlength' => 255,
      '#placeholder' => 'https://example.com',
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('保存する'),
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('プロフィールを見る'),
      '#url' => Url::fromRoute('instagram.profile', ['user' => $user->id()]),
      '#attributes' => ['class' => ['button']],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $user = $this->loadUser();

    // Avatar: persist the uploaded file and mark it permanent.
    $avatar = $form_state->getValue('field_avatar');
    if (!empty($avatar[0])) {
      $file = File::load($avatar[0]);
      if ($file && !$file->isPermanent()) {
        $file->setPermanent();
        $file->save();
      }
      $user->set('field_avatar', ['target_id' => $avatar[0]]);
    }
    else {
      $user->set('field_avatar', NULL);
    }

    $user->set('field_display_name', trim((string) $form_state->getValue('field_display_name')) ?: NULL);
    $user->set('field_bio', trim((string) $form_state->getValue('field_bio')) ?: NULL);
    $user->set('field_website', trim((string) $form_state->getValue('field_website')) ?: NULL);
    $user->save();

    $this->messenger()->addStatus($this->t('プロフィールを更新しました。'));
    $form_state->setRedirect('instagram.profile', ['user' => $user->id()]);
  }

}
