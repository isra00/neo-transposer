<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use NeoTransposer\Domain\PeopleCompatibleCalculation;
use NeoTransposer\Domain\Service\FeedbackRecorder;

/**
 * AJAX Controller to receive/record user feedback. This URL has NO CONTENT.
 */
class ReceiveFeedbackController extends Controller
{
    public function post(Request $request, FeedbackRecorder $feedbackRecorder): JsonResponse|RedirectResponse
    {
        $user = session('user');

        // This usually happens when the session times out (=> HTTP status 408).
        if (!$user || !$user->isLoggedIn()) {
            // The JSON body is superfluous since JS reads the status code only.
            return $request->ajax()
                ? response()->json([], 408)
                : redirect()->back();
        }

        // The song page sends users without a voice range to set it, so they never see the form.
        if (!$user->hasRange()) {
            return response()->json(['error' => 'The user has no voice range'], 400);
        }

        // Only what the song page can send: anything else is a script, or would make MySQL fail.
        $validator = Validator::make($request->all(), [
            'id_song'             => ['required', 'integer', Rule::exists('song', 'id_song')],
            'worked'              => ['required', 'boolean'],
            'pc_status'           => ['nullable', 'string', Rule::in(PeopleCompatibleCalculation::STATUS_MSG)],
            'transposition'       => ['nullable', 'string', 'in:centered1,centered2,notEquivalent,peopleCompatible'],
            'deviation'           => ['nullable', 'integer', 'between:-128,127'],
            'centered_score_rate' => ['nullable', 'numeric', 'between:-1000000,1000000'],
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 400);
        }

        $feedbackRecorder->recordFeedback(
            $user,
            (int) $request->get('id_song'),
            (bool) $request->get('worked'),
            $user->range,
            $request->get('pc_status'),
            (float) $request->get('centered_score_rate'),
            $request->get('deviation') ? (int) $request->get('deviation') : null,
            $request->get('transposition')
        );

        // Progressive enhancement: support form submission without AJAX, then refresh the page.
        if (!$request->ajax()) {
            $feedbackParam = str_replace(['1', '0'], ['yes', 'no'], (string) (int) $request->get('worked'));

            return redirect(
                route('transpose_song', ['id_song' => $request->get('id_song')]) . '?fb=' . $feedbackParam . '#feedback'
            );
        }

        return response()->json(['feedback' => 'received'], 200);
    }
}
