<?php

namespace App\Http\Resources;

use App\Models\Comment;
use Illuminate\Support\Arr;

final class PostCommentData
{
    public static function from(Comment $comment): array
    {
        $data = Arr::only($comment->attributesToArray(), ['id', 'post_id', 'user_id', 'comment', 'created_at']);
        $data['avatar'] = $comment->user?->path_img_avatar;
        $data['name'] = $comment->user?->apelido ?: 'usuario-'.$comment->user_id;
        $data['timeAgo'] = $comment->time_ago;

        if ($reply = $comment->reply) {
            $data['reply'] = [
                'id' => $reply->id,
                'name' => $reply->user?->apelido ?: 'usuario-'.$reply->user_id,
                'comment' => $reply->reply,
                'createdAt' => $reply->created_at->toISOString(),
                'timeAgo' => $reply->time_ago,
                'user_id' => $reply->user_id,
            ];
        }

        return $data;
    }
}
