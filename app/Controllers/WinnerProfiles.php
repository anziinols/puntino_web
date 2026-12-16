<?php

namespace App\Controllers;

use App\Libraries\AnalysisStats;
use App\Models\RaceProfileModel;

/**
 * Winner profiles (Racing menu): the common types of winner (market standing · run style · recent form) for each race
 * type, course, distance, track and class, from the race and winner profiles made by post-race reviews. Every user's
 * reviewed races count, each race once. GET winner-profiles?discipline=&meeting=&distance_band=&track=&race_class=
 */
class WinnerProfiles extends BaseController
{
    public function index()
    {
        $model = new RaceProfileModel();
        $disc  = (string) $this->request->getGet('discipline');
        $disc  = isset(AnalysisStats::DISCIPLINES[$disc]) ? $disc : '';

        $options = [];
        $scope   = ['discipline' => $disc];
        foreach (['meeting', 'distance_band', 'track', 'race_class'] as $k) {
            $options[$k] = $model->options($k, $disc);
            $v           = trim((string) $this->request->getGet($k));
            $scope[$k]   = isset($options[$k][$v]) ? $v : '';
        }

        return view('winner_profiles_index', [
            'scope'     => $scope,
            'options'   => $options,
            'stats'     => $model->stats($scope),
            'breakdown' => [
                'meeting'       => $scope['meeting'] === '' ? $model->breakdown($scope, 'meeting') : [],
                'distance_band' => $scope['distance_band'] === '' ? $model->breakdown($scope, 'distance_band') : [],
                'track'         => $scope['track'] === '' ? $model->breakdown($scope, 'track') : [],
                'race_class'    => $scope['race_class'] === '' ? $model->breakdown($scope, 'race_class') : [],
            ],
        ]);
    }
}
