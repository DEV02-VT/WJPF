<?php
/*
 * Shows what is known about an event of which only the date is fixed. Filled by
 * js/save_the_date.js from the data of render_save_the_date_data().
 */
?>
<div class="modal fade" id="saveTheDateModal" tabindex="-1" aria-labelledby="saveTheDateLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="saveTheDateLabel">Save the date</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="save-the-date-head">
                    <img class="save-the-date-logo" src="img/trophy.png" alt="">
                    <h6 class="save-the-date-name" id="saveTheDateTitle"></h6>
                </div>
                <table class="save-the-date-table mt-3">
                    <tr><td>Date</td><td id="saveTheDateDate"></td></tr>
                    <tr><td>Location</td><td id="saveTheDateLocation"></td></tr>
                    <tr><td>Organizer</td><td id="saveTheDateOrganizer"></td></tr>
                </table>
                <div class="alert alert-info mt-3 mb-0">So far only the date is fixed. Details about this event will follow.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
