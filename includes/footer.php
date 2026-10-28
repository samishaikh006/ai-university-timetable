<!-- =====================================================
     BOOTSTRAP JAVASCRIPT
     ===================================================== -->

<script
    src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js">
</script>


<!-- =====================================================
     SIDEBAR JAVASCRIPT
     ===================================================== -->

<script>

/* =====================================================
   FACULTY MENU
   ===================================================== */

function toggleFacultyMenu() {

    var menu = document.getElementById("facultyMenu");

    var arrow = document.getElementById("facultyArrow");

    if (!menu) {
        return;
    }

    if (menu.style.display === "none" || menu.style.display === "") {

        menu.style.display = "block";

        if (arrow) {
            arrow.innerHTML = "▲";
        }

    } else {

        menu.style.display = "none";

        if (arrow) {
            arrow.innerHTML = "▼";
        }

    }

}


/* =====================================================
   TIMETABLE MENU
   ===================================================== */

function toggleTimetableMenu() {

    var menu = document.getElementById("timetableMenu");

    var arrow = document.getElementById("timetableArrow");

    if (!menu) {
        return;
    }

    if (menu.style.display === "none" || menu.style.display === "") {

        menu.style.display = "block";

        if (arrow) {
            arrow.innerHTML = "▲";
        }

    } else {

        menu.style.display = "none";

        if (arrow) {
            arrow.innerHTML = "▼";
        }

    }

}

</script>


<!-- =====================================================
     CLOSE PAGE
     ===================================================== -->

</body>

</html>