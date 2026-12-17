jQuery(document).ready(function($) {
    // 1. Settings Page UI Toggle
    const qualityPreset = document.getElementById('toolszu_quality_preset');
    if (qualityPreset) {
        qualityPreset.addEventListener('change', function() {
            document.getElementById('custom_quality_wrap').style.display = (this.value === 'custom') ? 'block' : 'none';
        });
    }

    // 2. Bulk Optimization Logic
    let imageIds = [];
    let totalImages = 0;
    let currentIndex = 0;
    let isRunning = false;

    $('#toolszu-start-bulk').on('click', function() {
        isRunning = true;
        $(this).hide();
        $('#toolszu-stop-bulk').show();
        $('#toolszu-bulk-progress-wrap').show();
        $('#toolszu-bulk-status').text('Scanning media library...');

        $.post(toolszu_ajax.ajax_url, { 
            action: 'toolszu_get_bulk_list',
            _ajax_nonce: toolszu_ajax.nonce // Security Token Added
        }, function(response) {
            if (response.success && response.data.ids.length > 0) {
                imageIds = response.data.ids;
                totalImages = imageIds.length;
                currentIndex = 0;
                processNextImage();
            } else {
                $('#toolszu-bulk-status').text('🎉 All images are already optimized!');
                $('#toolszu-stop-bulk').hide();
                $('#toolszu-start-bulk').show();
            }
        });
    });

    $('#toolszu-stop-bulk').on('click', function() {
        isRunning = false;
        $(this).hide();
        $('#toolszu-start-bulk').show();
        $('#toolszu-bulk-status').text('Paused. ' + currentIndex + ' / ' + totalImages + ' processed.');
    });

    function processNextImage() {
        if (!isRunning) return;
        if (currentIndex >= totalImages) {
            $('#toolszu-bulk-status').text('✅ Bulk Optimization Complete! Processed ' + totalImages + ' images.');
            $('#toolszu-stop-bulk').hide();
            $('#toolszu-start-bulk').show();
            $('#toolszu-progress-bar').css('width', '100%').css('background', '#46b450');
            return;
        }

        let id = imageIds[currentIndex];
        let percent = Math.round((currentIndex / totalImages) * 100);
        
        $('#toolszu-progress-bar').css('width', percent + '%');
        $('#toolszu-bulk-status').text('Optimizing image ' + (currentIndex + 1) + ' of ' + totalImages + '...');

        $.post(toolszu_ajax.ajax_url, { 
            action: 'toolszu_process_single_bulk', 
            attachment_id: id,
            _ajax_nonce: toolszu_ajax.nonce // Security Token Added
        }, function(res) {
            currentIndex++;
            processNextImage();
        }).fail(function() {
            currentIndex++;
            processNextImage();
        });
    }
});