/**
 * @file
 * Instagram feed interactions: AJAX like button.
 */
(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.instagramLike = {
    attach: function (context) {
      once('ig-like', '.ig-like', context).forEach(function (button) {
        var icon = button.querySelector('.ig-like__icon');
        button.addEventListener('click', function () {
          if (button.classList.contains('is-busy')) {
            return;
          }
          var url = button.getAttribute('data-like-url');
          var card = button.closest('.ig-card');
          var counter = card ? card.querySelector('.ig-likes__count') : null;

          button.classList.add('is-busy');
          fetch(url, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
          })
            .then(function (response) {
              if (response.status === 403) {
                window.location.href = '/user/login';
                return null;
              }
              return response.json();
            })
            .then(function (data) {
              if (!data) {
                return;
              }
              if (counter && typeof data.likes !== 'undefined') {
                counter.textContent = data.likes;
              }
              button.classList.toggle('is-liked', !!data.liked);
              if (icon) {
                icon.textContent = data.liked ? '♥' : '♡';
              }
            })
            .catch(function () {})
            .finally(function () {
              button.classList.remove('is-busy');
            });
        });
      });
    }
  };

  Drupal.behaviors.instagramSave = {
    attach: function (context) {
      once('ig-save', '.ig-save', context).forEach(function (button) {
        button.addEventListener('click', function () {
          if (button.classList.contains('is-busy')) {
            return;
          }
          var url = button.getAttribute('data-save-url');
          button.classList.add('is-busy');
          fetch(url, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
          })
            .then(function (response) {
              if (response.status === 403) {
                window.location.href = '/user/login';
                return null;
              }
              return response.json();
            })
            .then(function (data) {
              if (!data) {
                return;
              }
              button.classList.toggle('is-saved', !!data.saved);
            })
            .catch(function () {})
            .finally(function () {
              button.classList.remove('is-busy');
            });
        });
      });
    }
  };

  Drupal.behaviors.instagramFollow = {
    attach: function (context) {
      once('ig-follow', '.ig-follow', context).forEach(function (button) {
        button.addEventListener('click', function () {
          if (button.classList.contains('is-busy')) {
            return;
          }
          var url = button.getAttribute('data-follow-url');
          button.classList.add('is-busy');
          fetch(url, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
          })
            .then(function (response) { return response.json(); })
            .then(function (data) {
              if (typeof data.following === 'undefined') {
                return;
              }
              if (data.following) {
                button.classList.add('is-following');
                button.textContent = 'フォロー中';
              } else {
                button.classList.remove('is-following');
                button.textContent = 'フォローする';
              }
              // Update the follower count on the profile page if present.
              if (button.getAttribute('data-follower-target') === 'profile') {
                var counter = document.querySelector('.ig-follower-count');
                if (counter && typeof data.follower_count !== 'undefined') {
                  counter.textContent = data.follower_count;
                }
              }
            })
            .catch(function () {})
            .finally(function () {
              button.classList.remove('is-busy');
            });
        });
      });
    }
  };

  Drupal.behaviors.instagramStory = {
    attach: function (context) {
      once('ig-story', '[data-ig-story]', context).forEach(function (root) {
        var slides = root.querySelectorAll('.ig-story__slide');
        var bars = root.querySelectorAll('.ig-story__bar');
        var closeUrl = root.querySelector('.ig-story__close');
        if (!slides.length) {
          return;
        }
        var current = 0;
        var timer = null;
        var DURATION = 5000;

        function render() {
          slides.forEach(function (s, i) {
            s.classList.toggle('is-active', i === current);
          });
          bars.forEach(function (b, i) {
            b.classList.remove('is-active', 'is-done');
            if (i < current) {
              b.classList.add('is-done');
            } else if (i === current) {
              // Force reflow so the CSS transition restarts.
              void b.offsetWidth;
              b.classList.add('is-active');
            }
          });
          clearTimeout(timer);
          timer = setTimeout(next, DURATION);
        }

        function next() {
          if (current < slides.length - 1) {
            current++;
            render();
          } else {
            clearTimeout(timer);
            if (closeUrl) {
              window.location.href = closeUrl.getAttribute('href');
            }
          }
        }

        function prev() {
          if (current > 0) {
            current--;
            render();
          }
        }

        var nextBtn = root.querySelector('[data-next]');
        var prevBtn = root.querySelector('[data-prev]');
        if (nextBtn) {
          nextBtn.addEventListener('click', next);
        }
        if (prevBtn) {
          prevBtn.addEventListener('click', prev);
        }
        document.addEventListener('keydown', function (e) {
          if (e.key === 'ArrowRight') {
            next();
          } else if (e.key === 'ArrowLeft') {
            prev();
          } else if (e.key === 'Escape' && closeUrl) {
            window.location.href = closeUrl.getAttribute('href');
          }
        });

        render();
      });
    }
  };
})(Drupal, once);
