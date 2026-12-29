// First, so it also catches the errors of everything loaded after it.
import './error_reporter.js';
import './stimulus_bootstrap.js';
import './launch.js';
import './offline/pages.js';
// On every page: it adds the double proof (csrf_token.js) to the forms. Left to Stimulus, it only came
// with the login and account pages, and elsewhere the heart was refused once the player had sent its own.
import './controllers/csrf_protection_controller.js';
/*
 * Welcome to your app's main JavaScript file!
 *
 * This file will be included onto the page via the importmap() Twig function,
 * which should already be in your base.html.twig.
 */
import './styles/tokens.css';
import './styles/base.css';
import './styles/layout.css';
import './styles/components.css';
import './styles/navbar.css';
import './styles/player.css';
import './styles/tracks.css';
import './styles/library.css';
import './styles/playlists.css';
import './styles/player-mood.css';
import './styles/albums.css';
import './styles/artists.css';
import './styles/home.css';
import './styles/imports.css';
import './styles/account.css';
import './styles/history.css';
import './styles/charts.css';
import './styles/admin.css';
import './styles/lyrics.css';
import './styles/offline.css';
import './styles/easter-eggs.css';
import './styles/recap.css';
