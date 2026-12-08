<?php
require_once "conexion.php";

$mensaje = "";
$error = "";

// 1. Nueva categoría
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["accion"] ?? "") === "crear_categoria") {
    $nombreCat = trim($_POST["nombre_categoria"] ?? "");
    if ($nombreCat === "") {
        $error = "Escribe el nombre de la categoría.";
    } else {
        $stmt = $conexion->prepare("INSERT INTO categorias (nombre) VALUES (?)");
        $stmt->bind_param("s", $nombreCat);
        $stmt->execute();
        $stmt->close();
        header("Location: inventario.php?msg=cat_ok");
        exit;
    }
}

// 2. Nuevo producto
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["accion"] ?? "") === "crear_producto") {
    $codigo = trim($_POST["codigo"] ?? "");
    $codigo = ($codigo === "") ? null : $codigo;
    $nombre = trim($_POST["nombre"] ?? "");
    $idCategoria = !empty($_POST["id_categoria"]) ? intval($_POST["id_categoria"]) : null;
    $precioCompra = floatval($_POST["precio_compra"] ?? 0);
    $precioVenta = floatval($_POST["precio_venta"] ?? 0);
    $existencia = intval($_POST["existencia"] ?? 0);

    if ($nombre === "" || $precioVenta <= 0) {
        $error = "Ingresa nombre y un precio de venta mayor a 0.";
    } else {
        $conexion->begin_transaction();
        try {
            $stmt = $conexion->prepare("
                INSERT INTO productos (codigo, nombre, id_categoria, precio_compra, precio_venta, existencia, activo)
                VALUES (?, ?, ?, ?, ?, ?, 1)
            ");
            $stmt->bind_param("ssiddi", $codigo, $nombre, $idCategoria, $precioCompra, $precioVenta, $existencia);
            $stmt->execute();
            $idProd = $conexion->insert_id;
            $stmt->close();

            if ($existencia > 0) {
                $motivo = "Existencia inicial";
                $stmtMov = $conexion->prepare("
                    INSERT INTO movimientos_inventario (id_producto, tipo, cantidad, motivo)
                    VALUES (?, 'Entrada', ?, ?)
                ");
                $stmtMov->bind_param("iis", $idProd, $existencia, $motivo);
                $stmtMov->execute();
                $stmtMov->close();
            }

            $conexion->commit();
            header("Location: inventario.php?msg=prod_ok");
            exit;
        } catch (Exception $e) {
            $conexion->rollback();
            $error = "Error al guardar producto (revisa que el código no esté repetido).";
        }
    }
}

// 3. Editar producto
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["accion"] ?? "") === "editar_producto") {
    $idProd = intval($_POST["id_producto"] ?? 0);
    $codigo = trim($_POST["codigo"] ?? "");
    $codigo = ($codigo === "") ? null : $codigo;
    $nombre = trim($_POST["nombre"] ?? "");
    $idCategoria = !empty($_POST["id_categoria"]) ? intval($_POST["id_categoria"]) : null;
    $precioCompra = floatval($_POST["precio_compra"] ?? 0);
    $precioVenta = floatval($_POST["precio_venta"] ?? 0);

    if ($idProd <= 0 || $nombre === "" || $precioVenta <= 0) {
        $error = "Datos inválidos al editar.";
    } else {
        $stmt = $conexion->prepare("
            UPDATE productos
            SET codigo = ?, nombre = ?, id_categoria = ?, precio_compra = ?, precio_venta = ?
            WHERE id_producto = ?
        ");
        $stmt->bind_param("ssiddi", $codigo, $nombre, $idCategoria, $precioCompra, $precioVenta, $idProd);
        if ($stmt->execute()) {
            $stmt->close();
            header("Location: inventario.php?msg=edit_ok");
            exit;
        }
        $error = "No se pudo actualizar (revisa que el código no esté repetido).";
        $stmt->close();
    }
}

// 4. Quitar producto
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["accion"] ?? "") === "quitar_producto") {
    $idProd = intval($_POST["id_producto"] ?? 0);
    if ($idProd > 0) {
        $stmt = $conexion->prepare("UPDATE productos SET activo = 0 WHERE id_producto = ?");
        $stmt->bind_param("i", $idProd);
        $stmt->execute();
        $stmt->close();
        header("Location: inventario.php?msg=quit_ok");
        exit;
    }
}

// 5. Entrada de stock
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["accion"] ?? "") === "entrada_stock") {
    $idProd = intval($_POST["id_producto"] ?? 0);
    $cantidad = intval($_POST["cantidad_entrada"] ?? 0);
    $motivo = trim($_POST["motivo"] ?? "Entrada de mercancía");

    if ($idProd <= 0 || $cantidad <= 0) {
        $error = "Selecciona un producto y una cantidad mayor a 0.";
    } else {
        $conexion->begin_transaction();
        try {
            $stmtUpd = $conexion->prepare("UPDATE productos SET existencia = existencia + ? WHERE id_producto = ? AND activo = 1");
            $stmtUpd->bind_param("ii", $cantidad, $idProd);
            $stmtUpd->execute();
            $stmtUpd->close();

            $stmtMov = $conexion->prepare("INSERT INTO movimientos_inventario (id_producto, tipo, cantidad, motivo) VALUES (?, 'Entrada', ?, ?)");
            $stmtMov->bind_param("iis", $idProd, $cantidad, $motivo);
            $stmtMov->execute();
            $stmtMov->close();

            $conexion->commit();
            header("Location: inventario.php?msg=stock_ok");
            exit;
        } catch (Exception $e) {
            $conexion->rollback();
            $error = "Error al agregar stock.";
        }
    }
}

$mensajes = [
    "cat_ok" => "Categoría guardada.",
    "prod_ok" => "Producto guardado.",
    "edit_ok" => "Producto actualizado.",
    "quit_ok" => "Producto quitado.",
    "stock_ok" => "Stock actualizado."
];
if (isset($_GET["msg"], $mensajes[$_GET["msg"]])) {
    $mensaje = $mensajes[$_GET["msg"]];
}

$categorias = [];
$resCat = $conexion->query("SELECT * FROM categorias ORDER BY nombre ASC");
if ($resCat) {
    while ($r = $resCat->fetch_assoc()) $categorias[] = $r;
}

$productos = [];
$resProd = $conexion->query("
    SELECT p.*, c.nombre AS nombre_categoria
    FROM productos p
    LEFT JOIN categorias c ON p.id_categoria = c.id_categoria
    WHERE p.activo = 1
    ORDER BY p.id_producto DESC
");
if ($resProd) {
    while ($r = $resProd->fetch_assoc()) $productos[] = $r;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventario</title>
    <link rel="stylesheet" href="css/estilos.css">
</head>
<body>
    <div class="contenedor">
        <header class="topbar">
            <h1>Inventario</h1>
            <nav class="nav-links">
                <a href="index.php">Inicio</a>
                <a href="caja.php">Caja</a>
                <a href="cobrar.php">Cobrar</a>
                <a href="inventario.php">Inventario</a>
            </nav>
        </header>

        <?php if ($mensaje): ?>
            <div class="alerta-ok"><?= htmlspecialchars($mensaje) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alerta-error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <section class="card">
            <h2>Nueva Categoría</h2>
            <form method="POST" class="form-simple">
                <input type="hidden" name="accion" value="crear_categoria">
                <label>Nombre
                    <input type="text" name="nombre_categoria" required>
                </label>
                <button type="submit">Agregar</button>
            </form>
        </section>

        <section class="card">
            <h2>Nuevo Producto</h2>
            <form method="POST" class="form-simple">
                <input type="hidden" name="accion" value="crear_producto">
                <label>Código
                    <input type="text" name="codigo">
                </label>
                <label>Nombre
                    <input type="text" name="nombre" required>
                </label>
                <label>Categoría
                    <select name="id_categoria">
                        <option value="">-- Sin categoría --</option>
                        <?php foreach ($categorias as $c): ?>
                            <option value="<?= $c["id_categoria"] ?>"><?= htmlspecialchars($c["nombre"]) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Compra ($)
                    <input type="number" step="0.01" min="0" name="precio_compra" value="0" required>
                </label>
                <label>Venta ($)
                    <input type="number" step="0.01" min="0.01" name="precio_venta" required>
                </label>
                <label>Existencia
                    <input type="number" min="0" name="existencia" value="0" required>
                </label>
                <button type="submit">Guardar Producto</button>
            </form>
        </section>

        <section class="card" id="caja_editar" style="display:none;">
            <h2>Editar Producto</h2>
            <form method="POST" class="form-simple">
                <input type="hidden" name="accion" value="editar_producto">
                <input type="hidden" name="id_producto" id="edit_id">
                <label>Código
                    <input type="text" name="codigo" id="edit_codigo">
                </label>
                <label>Nombre
                    <input type="text" name="nombre" id="edit_nombre" required>
                </label>
                <label>Categoría
                    <select name="id_categoria" id="edit_categoria">
                        <option value="">-- Sin categoría --</option>
                        <?php foreach ($categorias as $c): ?>
                            <option value="<?= $c["id_categoria"] ?>"><?= htmlspecialchars($c["nombre"]) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Compra ($)
                    <input type="number" step="0.01" min="0" name="precio_compra" id="edit_compra" required>
                </label>
                <label>Venta ($)
                    <input type="number" step="0.01" min="0.01" name="precio_venta" id="edit_venta" required>
                </label>
                <button type="submit">Guardar Cambios</button>
                <button type="button" class="btn-sec" onclick="cerrarEdicion()">Cancelar</button>
            </form>
        </section>

        <section class="card">
            <h2>Agregar Stock</h2>
            <form method="POST" class="form-simple">
                <input type="hidden" name="accion" value="entrada_stock">
                <label>Producto
                    <select name="id_producto" required>
                        <option value="">-- Selecciona --</option>
                        <?php foreach ($productos as $p): ?>
                            <option value="<?= $p["id_producto"] ?>">
                                <?= htmlspecialchars($p["nombre"]) ?> (Actual: <?= $p["existencia"] ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Cantidad
                    <input type="number" min="1" name="cantidad_entrada" required>
                </label>
                <label>Motivo
                    <input type="text" name="motivo" value="Surtido">
                </label>
                <button type="submit">Sumar Stock</button>
            </form>
        </section>

        <section class="card">
            <h2>Productos</h2>
            <div class="tabla-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Código</th>
                            <th>Nombre</th>
                            <th>Categoría</th>
                            <th>Compra</th>
                            <th>Venta</th>
                            <th>Existencia</th>
                            <th>Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($productos) > 0): ?>
                            <?php foreach ($productos as $p): ?>
                                <tr>
                                    <td><?= htmlspecialchars($p["codigo"] ?? "-") ?></td>
                                    <td><?= htmlspecialchars($p["nombre"]) ?></td>
                                    <td><?= htmlspecialchars($p["nombre_categoria"] ?? "Sin categoría") ?></td>
                                    <td>$<?= number_format($p["precio_compra"], 2) ?></td>
                                    <td>$<?= number_format($p["precio_venta"], 2) ?></td>
                                    <td><?= $p["existencia"] ?></td>
                                    <td>
                                        <button type="button" onclick='cargarEdicion(<?= json_encode([
                                            "id_producto" => $p["id_producto"],
                                            "codigo" => $p["codigo"] ?? "",
                                            "nombre" => $p["nombre"],
                                            "id_categoria" => $p["id_categoria"] ?? "",
                                            "precio_compra" => $p["precio_compra"],
                                            "precio_venta" => $p["precio_venta"]
                                        ], JSON_UNESCAPED_UNICODE) ?>)'>Editar</button>

                                        <form method="POST" style="display:inline;" onsubmit="return confirm('¿Quitar producto?');">
                                            <input type="hidden" name="accion" value="quitar_producto">
                                            <input type="hidden" name="id_producto" value="<?= $p["id_producto"] ?>">
                                            <button type="submit" class="btn-sec">Quitar</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="7">No hay productos registrados.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <script>
    function cargarEdicion(p) {
        document.getElementById("caja_editar").style.display = "block";
        document.getElementById("edit_id").value = p.id_producto;
        document.getElementById("edit_codigo").value = p.codigo;
        document.getElementById("edit_nombre").value = p.nombre;
        document.getElementById("edit_categoria").value = p.id_categoria;
        document.getElementById("edit_compra").value = p.precio_compra;
        document.getElementById("edit_venta").value = p.precio_venta;
        document.getElementById("caja_editar").scrollIntoView({ behavior: "smooth" });
    }
    function cerrarEdicion() {
        document.getElementById("caja_editar").style.display = "none";
    }
    </script>
</body>
</html>