<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCommentRequest;
use App\Http\Resources\PostCommentData;
use App\Models\Comment;
use App\Models\Post;

class CommentController extends Controller
{
    /**
     * Display a listing of comments for a post.
     */
    public function index(string $postId)
    {
        $post = Post::findOrFail($postId);
        $comments = Comment::with(['user:id,apelido,path_img_avatar', 'reply.user:id,apelido'])
            ->where('post_id', $postId)
            ->orderBy('created_at', 'desc')
            ->get();

        $comments = $comments->map(PostCommentData::from(...))->values();

        return response()->json([
            'data' => $comments,
        ]);
    }

    /**
     * Store a newly created comment.
     */
    public function store(StoreCommentRequest $request, string $postId)
    {
        $post = Post::findOrFail($postId);

        $comment = Comment::create([
            'post_id' => $postId,
            'user_id' => $request->user()->id,
            'comment' => $request->validated()['comment'],
        ]);

        $comment->load(['user:id,apelido,path_img_avatar', 'reply.user:id,apelido']);

        $commentData = PostCommentData::from($comment);

        return response()->json([
            'message' => 'Comentário criado com sucesso.',
            'data' => $commentData,
        ], 201);
    }

    /**
     * Remove the specified comment.
     */
    public function destroy(string $id)
    {
        $comment = Comment::findOrFail($id);
        $user = auth()->user();

        if (! $user->isAdmin() && $comment->user_id !== $user->id) {
            return response()->json([
                'message' => 'Você não tem permissão para deletar este comentário.',
            ], 403);
        }

        $comment->delete();

        return response()->json([
            'message' => 'Comentário deletado com sucesso.',
        ]);
    }
}
