jQuery(document).ready(function($){
  $('#ai-search-btn').on('click', function(){
    var q = $('#ai-search-q').val();
    if (!q) return alert('Enter a query');
    $('#ai-search-results').text('Searching...');

    $.ajax({
      url: aiSearchWP.rest_url,
      method: 'POST',
      beforeSend: function(xhr){ xhr.setRequestHeader('X-WP-Nonce', aiSearchWP.nonce); },
      data: JSON.stringify({ q: q }),
      contentType: 'application/json',
      success: function(r){
        if (r && r.answer) {
          var html = '<div class="ai-answer"><h3>Answer</h3><p>' + r.answer + '</p></div>';
          if (r.sources && r.sources.length) {
            html += '<h4>Sources</h4><ul>';
            r.sources.forEach(function(s){ html += '<li><a href="'+s.url+'" target="_blank">'+s.title+'</a> (score:'+ (s.score.toFixed(3)) +')</li>'; });
            html += '</ul>';
          }
          $('#ai-search-results').html(html);
        } else {
          $('#ai-search-results').text('No answer.');
        }
      },
      error: function(e){
        var msg = 'Error';
        if (e && e.responseJSON && e.responseJSON.message) msg = e.responseJSON.message;
        $('#ai-search-results').text('Error: ' + msg);
      }
    });
  });
});
