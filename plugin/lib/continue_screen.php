<?php
/* Native r25 movie list; only the local/server id boundary is adapted. */
class CbmlContinueScreen extends GenreMoviesScreen {
    public function get_id() { return 'cbml_continue'; }
    public function get_open_action($media_url,$caption=null) {
        return ActionFactory::open_folder(MediaURL::encode($media_url->to_array()),$caption);
    }
    protected function get_movie_id_range(MediaURL $media_url,$from_ndx) {
        $objects = MovieHelper::filter_mdb_movie_objects(
            WatchHistory::get_instance()->get_continue_watch_movie_objects(),
            HD::get($media_url,'series',-1),20000);
        $ids=array(); foreach ($objects as $movie) $ids[]=$movie->id;
        $total=count($ids); if ($from_ndx >= $total && $total) return null;
        $chunk=array_slice($ids,$from_ndx,64);
        $cache=DunemdbCache::get_instance(); $remote=array();
        MainHelper::$custom_cache->ensure_loaded();
        foreach ($chunk as $id) {
            if (CustomDunemdb::is_user_movie_id($id))
                CustomDunemdb::ensure_movie_cached($id);
            else if (!isset($cache->movie_by_id[$id])) $remote[]=$id;
        }
        /* The firmware's original all_continue sends m-* ids to the server.
           Only server ids may cross this boundary; local records stay local. */
        if ($remote) {
            $result=DunemdbApi::get_instance()->api_movies_by_ids($remote,$cache->get_lang());
            if (!isset($result)) throw new Exception('CONTINUE_UNAVAILABLE');
            $cache->parse_short_movie_list($result);
        }
        return new MovieIdRange($from_ndx,$total,$chunk,false);
    }
}
