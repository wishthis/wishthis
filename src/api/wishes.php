<?php

/**
 * Wishes
 *
 * @category API
 */

namespace wishthis;

global $page, $database;

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        $getWish = isset($_GET['wish_id']);

        if ($getWish) {
            $wish = Wish::getFromId($_GET['wish_id']);

            $response['info'] = $wish->serialise();

            if (isset($_GET['wishlist_user'])) {
                $response['html'] = $wish->getCard($_GET['wishlist_user']);
            }
        } elseif (!empty($_GET['wish_url'])) {
            if (isset($_GET['isAffiliate'])) {
                $wishUrl = \base64_decode($_GET['wish_url']);

                $response['isAffiliate'] = Wish::hasAffiliateLink($wishUrl);
            } else {
                $url   = trim($_GET['wish_url']);
                $cache = new Cache\Embed($url);
                $info  = $cache->get(true);

                if (isset($info->url) && $info->url) {
                    $code = URL::getResponseCode($info->url);

                    if ($code < 200 || $code >= 400) {
                        $info->url = $url;
                    }
                }

                $response = [
                    'info' => $info,
                ];
            }
        } elseif (isset($_GET['wishlist_id'], $_GET['wishlist_style'], $_GET['wish_priority'])) {
            /**
             * Get wishes by priority
             */
            $wishlist                                 = Wishlist::getFromId($_GET['wishlist_id']);
            $options                                  = [
                'style' => $_GET['wishlist_style'],
            ];
            $where                                    = [
                'priority' => '`priority` = :wish_priority',
            ];
            $options['placeholders']['wish_priority'] = $_GET['wish_priority'];

            if (-1 === \intval($_GET['wish_priority'])) {
                unset($where['priority']);
                unset($options['placeholders']['wish_priority']);
            }

            if (empty($_GET['wish_priority'])) {
                $where['priority'] = '`priority` IS NULL';
            }

            $options['WHERE'] = '(' . \implode(') AND (', $where) . ')';

            $wishes = \array_map(
                function (Wish $wish) use ($wishlist) {
                    $wish->card = $wish->getCard($wishlist->user);

                    return $wish;
                },
                $wishlist->getWishes($options)
            );

            $response['results'] = $wishes;
        }
        break;

    case 'POST':
        if (isset($_POST['wishlist_id']) || isset($_POST['wish_id'])) {
            /**
             * Save wish
             */
            if (
                   empty($_POST['wish_title'])
                && empty($_POST['wish_description'])
                && empty($_POST['wish_url'])
            ) {
                break;
            }

            $user       = User::getCurrent();
            $wishlistId = \filter_input(
                \INPUT_POST,
                'wishlist_id',
                \FILTER_SANITIZE_NUMBER_INT
            );

            if (!$user->ownsWishlist($wishlistId)) {
                \http_response_code(403);

                die(__('You may only modify wishlists you own.'));
            }

            if (isset($_POST['wish_id'])) {
                $wishId = \filter_input(
                    \INPUT_POST,
                    'wish_id',
                    \FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );

                if (!$wishId) {
                    $wishId = 0;
                }

                $userOwnsWish = $user->ownsWish($wishId);

                if (!$userOwnsWish) {
                    \http_response_code(403);

                    die(__('You may only modify wishes you own.'));
                }
            }

            $wish_title          = addslashes(filter_input(INPUT_POST, 'wish_title', FILTER_SANITIZE_SPECIAL_CHARS) ?? '');
            $wish_description    = addslashes(filter_input(INPUT_POST, 'wish_description', FILTER_SANITIZE_SPECIAL_CHARS) ?? '');
            $wish_image          = addslashes(filter_input(INPUT_POST, 'wish_image', FILTER_SANITIZE_URL) ?? '');
            $wish_url            = addslashes(filter_input(INPUT_POST, 'wish_url', FILTER_SANITIZE_URL) ?? '');
            $wish_priority       = filter_input(INPUT_POST, 'wish_priority', FILTER_SANITIZE_NUMBER_INT);
            $wish_is_purchasable = isset($_POST['wish_is_purchasable']);

            if ('' === $wish_priority) {
                $wish_priority = null;
            }

            if (Wish::NO_IMAGE === $wish_image) {
                $wish_image = '';
            }

            if (isset($_POST['wish_id'], $_POST['wishlist_id'])) {
                /** Update wish */
                $wish = Wish::getFromId($_POST['wish_id']);

                /** Update wish information */
                if (!empty($wish_url)) {
                    $cache = new Cache\Embed($wish_url);
                    $info  = $cache->get(true);

                    if (empty($wish_title) && empty($wish->title)) {
                        $wish_title = Sanitiser::getTitle($info->title);
                    }

                    if (empty($wish_description) && empty($wish->description)) {
                        $wish_description = Sanitiser::getText($info->description);
                    }

                    /** Image */
                    if (empty($wish_image) && empty($wish->image)) {
                        if (!empty($info->image)) {
                            $codeImage = URL::getResponseCode($info->image);

                            if ($codeImage >= 200 && $codeImage < 400) {
                                $wish_image = '"' . $info->image . '"';
                            }
                        }
                    }

                    $response = [
                        'info' => $info,
                    ];
                }

                /** Update */
                $wish_title       = empty($wish_title) ? null : \substr($wish_title, 0, 128);
                $wish_description = empty($wish_description) ? null : $wish_description;
                $wish_image       = empty($wish_image) || Wish::NO_IMAGE === $wish_image ? null : $wish_image;
                $wish_url         = empty($wish_url) ? null : \substr(Wish::getAffiliateLink($wish_url), 0, 255);
                $wish_priority    = empty($wish_priority) ? null : $wish_priority;

                $database
                ->query(
                    'UPDATE `wishes`
                        SET `wishlist`       = :wishlist_id,
                            `title`          = :wish_title,
                            `description`    = :wish_description,
                            `image`          = :wish_image,
                            `url`            = :wish_url,
                            `priority`       = :wish_priority,
                            `is_purchasable` = :wish_is_purchasable
                      WHERE `id`             = :wish_id',
                    [
                        'wishlist_id'         => $wish->getWishlistId(),
                        'wish_title'          => $wish_title,
                        'wish_description'    => $wish_description,
                        'wish_image'          => $wish_image,
                        'wish_url'            => $wish_url,
                        'wish_priority'       => $wish_priority,
                        'wish_is_purchasable' => $wish_is_purchasable,
                        'wish_id'             => $wish->getId(),
                    ]
                );

                /**
                 * Product
                 */
                $wish_price = empty($_POST['wish_price']) || 'false' === $wish_is_purchasable
                            ? null
                            : Sanitiser::getNumber($_POST['wish_price']);

                $database
                ->query(
                    'REPLACE INTO `products`
                    (
                        `wish`,
                        `price`
                    ) VALUES (
                        :wish_id,
                        :wish_price
                    );',
                    [
                        'wish_id'    => $wish->getId(),
                        'wish_price' => $wish_price,
                    ]
                );

                $response['lastInsertId'] = $wish->getId();
            } elseif (isset($_POST['wishlist_id'])) {
                /** Insert wish */
                $wishlist_id = $_POST['wishlist_id'];

                /** Update wish information */
                if (!empty($wish_url)) {
                    $cache = new Cache\Embed($wish_url);
                    $info  = $cache->get(true);

                    if (empty($wish_title) && isset($info->title)) {
                        $wish_title = Sanitiser::getTitle($info->title);
                    }

                    if (empty($wish_description) && isset($info->description)) {
                        $wish_description = Sanitiser::getText($info->description);
                    }

                    /** Image */
                    if (empty($wish_image) && empty($wish->image)) {
                        if (!empty($info->image)) {
                            $codeImage = URL::getResponseCode($info->image);

                            if ($codeImage >= 200 && $codeImage < 400) {
                                $wish_image = $info->image;
                            }
                        }
                    }

                    $response = [
                        'info' => $info,
                    ];
                }

                /** Update */
                $wish_title       = empty($wish_title) ? null : \substr($wish_title, 0, 128) ;
                $wish_description = empty($wish_description) ? null : $wish_description ;
                $wish_image       = empty($wish_image) || Wish::NO_IMAGE === $wish_image ? null : $wish_image ;
                $wish_url         = empty($wish_url) ? null : \substr(Wish::getAffiliateLink($wish_url), 0, 255);

                $database
                ->query(
                    'INSERT INTO `wishes`
                    (
                        `wishlist`,
                        `title`,
                        `description`,
                        `image`,
                        `url`,
                        `priority`,
                        `is_purchasable`
                    ) VALUES (
                         :wishlist_id,
                         :wish_title,
                         :wish_description,
                         :wish_image,
                         :wish_url,
                         :wish_priority,
                         :wish_is_purchasable
                    );',
                    [
                        'wishlist_id'         => $wishlist_id,
                        'wish_title'          => $wish_title,
                        'wish_description'    => $wish_description,
                        'wish_image'          => $wish_image,
                        'wish_url'            => $wish_url,
                        'wish_priority'       => $wish_priority,
                        'wish_is_purchasable' => $wish_is_purchasable,
                    ]
                );

                /**
                 * Product
                 */
                $wish_id    = $database->lastInsertId();
                $wish_price = !empty($_POST['wish_price']) ? Sanitiser::getNumber($_POST['wish_price']) : null;

                if ($wish_price > 0) {
                    $database
                    ->query(
                        'INSERT INTO `products`
                        (
                            `wish`,
                            `price`
                        ) VALUES (
                            :wish_id,
                            :wish_price
                        );',
                        [
                            'wish_id'    => $wish_id,
                            'wish_price' => $wish_price,
                        ]
                    );
                }

                $response['lastInsertId'] = $wish_id;
            }
        }
        break;

    case 'PUT':
        $_PUT = $this->input;

        if (isset($_PUT['wish_id'], $_PUT['wish_status'])) {
            /**
             * Update Wish Status
             */
            $wish_status = Sanitiser::getStatus($_PUT['wish_status']);
            $wish_id     = Sanitiser::getNumber($_PUT['wish_id']);

            if (Wish::STATUS_TEMPORARY === $wish_status) {
                $wish_status =  \time();
            }

            $database->query(
                'UPDATE `wishes`
                    SET `status` = :wish_status
                  WHERE `id`     = :wish_id',
                [
                    'wish_status' => $wish_status,
                    'wish_id'     => $wish_id,
                ]
            );

            $response['success'] = true;
        } elseif (isset($_PUT['wish_id'], $_PUT['wish_url_current'], $_PUT['wish_url_proposed'])) {
            /**
             * Update Wish URL
             */
            $user = User::getCurrent();

            $wishId = \filter_input(
                \INPUT_POST,
                'wish_id',
                \FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );

            if (!$wishId) {
                $wishId = 0;
            }

            $userOwnsWish = $user->ownsWish($wishId);

            if (!$userOwnsWish) {
                \http_response_code(403);

                die(__('You may only modify wishes you own.'));
            }

            $database->query(
                'UPDATE `wishes`
                    SET `url` = :wish_url_proposed
                  WHERE `id`  = :wish_id',
                [
                    'wish_url_proposed' => Sanitiser::getURL($_PUT['wish_url_proposed']),
                    'wish_id'           => $wishId,
                ]
            );

            $response['success'] = true;
        }
        break;

    case 'DELETE':
        $_DELETE = $this->input;

        $user = User::getCurrent();

        if (!$user->isLoggedIn()) {
            \http_response_code(403);
            die(__('You must be logged in to delete a wish.'));

            return;
        }

        $user_id = $user->getId();

        $userOwnsWishQuery = $database->query(
            '  SELECT `wishes`.`id`    AS "wish_id",
                      `wishlists`.`id` AS "wishlist_id",
                      `users`.`id`     AS "user_id"
                 FROM `wishes`
            LEFT JOIN `wishlists` ON `wishes`.`wishlist` = `wishlists`.`id`
            LEFT JOIN `users`     ON `wishlists`.`user`  = `users`.`id`
                WHERE `wishes`.`id` = :wish_id
                  AND `users`.`id`  = :user_id',
            [
                'wish_id' => $_DELETE['wish_id'],
                'user_id' => $user_id,
            ]
        );
        $userOwnsWishData  = $userOwnsWishQuery->fetch(\PDO::FETCH_ASSOC);
        $userOwnsWish      = isset($userOwnsWishData['user_id']) && $userOwnsWishData['user_id'] === $user_id;

        if (!$userOwnsWish) {
            \http_response_code(403);
            die(__('You must own a wish in order to delete it.'));

            return;
        }

        if (isset($_DELETE['wish_id'])) {
            $database->query(
                'DELETE FROM `wishes`
                       WHERE `id` = :wish_id',
                [
                    'wish_id' => Sanitiser::getNumber($_DELETE['wish_id']),
                ]
            );

            $response['success'] = true;
        }

        break;
}
