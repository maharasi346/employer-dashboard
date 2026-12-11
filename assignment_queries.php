<?php
/**
 * Assignment Queries Script
 * This script contains functions for smart assignment queries using PDO prepared statements.
 */

// Include the database connection
require_once 'db.php';

/**
 * Fetch all unassigned projects
 * Query 1: Fetch ONLY projects that are currently 'unassigned'
 * @param PDO $pdo Database connection
 * @return array Array of unassigned projects
 */
function getUnassignedProjects($pdo) {
    try {
        // Prepare the query to select unassigned projects
        $stmt = $pdo->prepare("
            SELECT
                p.id,
                p.project_name,
                COALESCE(pa.quotation, 0) AS quotation,
                pd.start_date,
                pd.deadline,
                c.client_name,
                c.mobile_no,
                c.email,
                c.address,
                pd.description,
                p.status
            FROM projects p
            LEFT JOIN project_details pd ON pd.project_id = p.id
            LEFT JOIN project_amount pa ON pa.project_id = p.id
            LEFT JOIN clients c ON c.id = pd.client_id
            WHERE p.status = 'unassigned'
        ");

        // Execute the query
        $stmt->execute();

        // Fetch all results as associative array
        $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $projects;

    } catch (PDOException $e) {
        // Handle any database errors
        die("Error fetching unassigned projects: " . $e->getMessage());
    }
}

/**
 * Fetch all available employees
 * Query 2: Fetch ONLY employees who are currently available
 * (i.e., not linked to an active/ongoing project in the assignments table)
 * @param PDO $pdo Database connection
 * @return array Array of available employees
 */
function getAvailableEmployees($pdo) {
    try {
        // Prepare the query to select employees not assigned to active projects.
        $stmt = $pdo->prepare("
            SELECT id, name, phone, email, address, user_id, employee_status, created_at
            FROM employee_people
            WHERE id NOT IN (
                SELECT a.employee_id
                FROM assignments a
                JOIN projects p ON a.project_id = p.id
                WHERE p.status IN ('assigned', 'ongoing', 'in_process', 'on_hold')
            )
        ");

        // Execute the query
        $stmt->execute();

        // Fetch all results as associative array
        $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $employees;

    } catch (PDOException $e) {
        // Handle any database errors
        die("Error fetching available employees: " . $e->getMessage());
    }
}

// Example usage (for testing purposes, remove in production)
/*
// Get unassigned projects
$unassignedProjects = getUnassignedProjects($pdo);
echo "<h2>Unassigned Projects:</h2>";
foreach ($unassignedProjects as $project) {
    echo "ID: {$project['id']}, Name: {$project['project_name']}<br>";
}

// Get available employees
$availableEmployees = getAvailableEmployees($pdo);
echo "<h2>Available Employees:</h2>";
foreach ($availableEmployees as $employee) {
    echo "ID: {$employee['id']}, Name: {$employee['name']}, User ID: {$employee['user_id']}<br>";
}
*/
?>
